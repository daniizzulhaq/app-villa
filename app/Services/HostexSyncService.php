<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\HostexException;
use App\Models\Booking;
use App\Models\BookingPlatform;
use App\Models\Villa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HostexSyncService
{
    public function __construct(private HostexClient $client, private HostexIncomeService $incomes) {}

    /** Pulls bookings into the local database; never writes to Hostex or the OTA. */
    public function syncVilla(Villa $villa, ?string $from = null, ?string $to = null): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'cancelled' => 0, 'skipped' => 0, 'foreign_currency' => 0,
            'income_created' => 0, 'income_updated' => 0, 'income_voided' => 0, 'income_pending' => 0, 'error' => null];
        try {
            return Cache::store('file')->lock('hostex-sync', 300)->block(5, function () use ($villa, $from, $to, $result) {
                if (config('propertyme.channel_manager_provider') !== 'hostex' || ! $villa->hostex_property_id || ! $villa->is_active) {
                    throw new HostexException('An active villa with a verified Hostex mapping is required.');
                }
                if ($villa->channels()->where('is_active', true)->whereNotNull('ical_url')->where('ical_url', '!=', '')->exists()) {
                    throw new HostexException('Disable this villa\'s iCal imports before using Hostex to avoid duplicate bookings.');
                }
                $from ??= today($villa->timezone)->subYear()->toDateString();
                $to ??= today($villa->timezone)->addYear()->toDateString();
                $rows = $this->client->reservations((int) $villa->hostex_property_id, $from, $to);
                $platforms = BookingPlatform::pluck('id', 'slug');

                return DB::transaction(function () use ($villa, $rows, $platforms, $result) {
                    $current = Villa::lockForUpdate()->findOrFail($villa->id);
                    if ((string) $current->hostex_property_id !== (string) $villa->hostex_property_id || ! $current->is_active) {
                        throw new HostexException('Villa mapping changed during sync. Retry the synchronization.');
                    }
                    foreach ($rows as $row) {
                        $attributes = $this->attributes($current, $row, $platforms->all());
                        $booking = Booking::withTrashed()->where('hostex_stay_code', $row['stay_code'])->lockForUpdate()->first();
                        if ($booking && ($booking->source !== 'hostex' || $booking->villa_id !== $current->id)) {
                            throw new HostexException('A Hostex stay is already assigned to another local villa. Preview its allocation: php artisan propertyme:hostex-reallocate --villa='.$current->id);
                        }
                        if ($booking?->trashed()) {
                            $result['skipped']++;

                            continue;
                        }
                        if ($attributes['booking_ref'] && Booking::where('villa_id', $current->id)
                            ->where('platform_id', $attributes['platform_id'])->where('booking_ref', $attributes['booking_ref'])
                            ->where('source', '!=', 'hostex')->exists()) {
                            throw new HostexException('A booking reference already exists outside Hostex. Reconcile it before importing to avoid duplicates.');
                        }
                        $new = ! $booking;
                        $booking ??= new Booking;
                        $newCancellation = $attributes['status'] === BookingStatus::Cancelled && $booking->status !== BookingStatus::Cancelled;
                        // A manually entered or reconciled payout price stays under local control.
                        if (! $new && in_array($booking->price_source, ['manual', 'import'], true)) {
                            unset($attributes['total_price'], $attributes['price_source']);
                        }
                        // Repeated cancellations retain their original local timestamp.
                        if ($attributes['status'] === BookingStatus::Cancelled && $booking->cancelled_at) {
                            $attributes['cancelled_at'] = $booking->cancelled_at;
                        }
                        $booking->forceFill($attributes);
                        if ($attributes['hostex_rate_currency'] && $attributes['hostex_rate_currency'] !== 'IDR') {
                            $result['foreign_currency']++;
                        }
                        if ($new || $booking->isDirty()) {
                            $booking->save();
                            $result[$new ? 'created' : 'updated']++;
                            $result['cancelled'] += (int) $newCancellation;
                        } else {
                            $result['unchanged']++;
                        }
                        foreach ($this->incomes->sync($booking) as $key => $count) {
                            $result[$key] += $count;
                        }
                    }
                    // Absence from a filtered response never cancels an existing booking.
                    $current->forceFill(['hostex_last_synced_at' => now(), 'hostex_last_success_at' => now(), 'hostex_last_error' => null])->save();

                    return $result;
                });
            });
        } catch (Throwable $exception) {
            $result['error'] = $exception instanceof HostexException ? $exception->getMessage() : 'Hostex sync failed. No booking changes saved; check configuration and try again.';
            // Diagnostic categories only: never log SQL bindings, guest data or HTTP headers.
            $result['diagnostic'] = class_basename($exception);
            if ($exception instanceof QueryException) {
                $code = (string) ($exception->errorInfo[0] ?? '');
                $result['diagnostic'] .= preg_match('/^[A-Z0-9]{5}$/', $code) ? ' SQLSTATE '.$code : '';
            }
            $villa->forceFill(['hostex_last_synced_at' => now(), 'hostex_last_error' => $result['error']])->save();

            return $result;
        }
    }

    /** Preview by default. Applying only attaches unique, exact matches to Hostex. */
    public function reconcileVilla(Villa $villa, bool $apply = false, ?string $from = null, ?string $to = null): array
    {
        $result = ['entries' => [], 'eligible' => 0, 'conflicts' => 0, 'applied' => 0, 'error' => null];
        try {
            return Cache::store('file')->lock('hostex-sync', 300)->block(5, function () use ($villa, $apply, $from, $to, $result) {
                if (config('propertyme.channel_manager_provider') !== 'hostex' || ! $villa->hostex_property_id || ! $villa->is_active) {
                    throw new HostexException('An active villa with a verified Hostex mapping is required.');
                }
                if ($apply && $villa->channels()->where('is_active', true)->whereNotNull('ical_url')->where('ical_url', '!=', '')->exists()) {
                    throw new HostexException('Disable this villa\'s iCal imports before applying reconciliation.');
                }
                $rows = $this->client->reservations((int) $villa->hostex_property_id,
                    $from ?? today($villa->timezone)->subYear()->toDateString(),
                    $to ?? today($villa->timezone)->addYear()->toDateString());
                $platforms = BookingPlatform::pluck('id', 'slug')->all();

                return DB::transaction(function () use ($villa, $rows, $platforms, $apply, $result) {
                    $current = Villa::lockForUpdate()->findOrFail($villa->id);
                    if ((string) $current->hostex_property_id !== (string) $villa->hostex_property_id || ! $current->is_active) {
                        throw new HostexException('Villa mapping changed during reconciliation. Retry the preview.');
                    }
                    $matches = [];
                    foreach ($rows as $row) {
                        $attributes = $this->attributes($current, $row, $platforms);
                        if (! $attributes['booking_ref']) {
                            continue; // Never infer identity from dates or a guest name alone.
                        }
                        $legacy = Booking::where('villa_id', $current->id)->where('platform_id', $attributes['platform_id'])
                            ->where('booking_ref', $attributes['booking_ref'])->where('source', '!=', 'hostex')
                            ->lockForUpdate()->get();
                        if ($legacy->isEmpty()) {
                            continue;
                        }
                        $existing = Booking::withTrashed()->where('hostex_stay_code', $row['stay_code'])->lockForUpdate()->first();
                        $reason = null;
                        if ($legacy->count() !== 1) {
                            $reason = 'Multiple existing bookings share this reference.';
                        } elseif ($existing || $legacy->first()->hostex_stay_code) {
                            $reason = 'A Hostex identifier is already assigned; records require manual review.';
                        } elseif (! in_array($legacy->first()->source, ['ical', 'manual', 'import'], true)) {
                            $reason = 'Unsupported existing source; manual review required.';
                        } elseif ($legacy->first()->check_in->toDateString() !== $attributes['check_in']
                            || $legacy->first()->check_out->toDateString() !== $attributes['check_out']) {
                            $reason = 'Check-in or check-out differs; manual review required.';
                        }
                        foreach ($legacy as $booking) {
                            $entry = [
                                'booking_id' => $booking->id, 'source' => $booking->source,
                                'check_in' => $booking->check_in->toDateString(), 'check_out' => $booking->check_out->toDateString(),
                                'hostex_check_in' => $attributes['check_in'], 'hostex_check_out' => $attributes['check_out'],
                                'stay_code' => $row['stay_code'], 'incomes' => $booking->incomes()->count(),
                                'reason' => $reason,
                            ];
                            $result['entries'][] = $entry;
                            if ($reason === null) {
                                $matches[] = ['booking' => $booking, 'stay_code' => $row['stay_code']];
                            }
                        }
                    }
                    // One existing booking cannot stand for two Hostex stays in a group.
                    $counts = array_count_values(array_map(fn ($match) => $match['booking']->id, $matches));
                    foreach ($result['entries'] as &$entry) {
                        if ($entry['reason'] === null && $counts[$entry['booking_id']] > 1) {
                            $entry['reason'] = 'Multiple Hostex stays match this booking; manual review required.';
                        }
                        $result[$entry['reason'] === null ? 'eligible' : 'conflicts']++;
                    }
                    unset($entry);
                    if ($apply && $result['conflicts']) {
                        $result['error'] = 'Reconciliation has ambiguous or mismatched records. No changes saved. Review the listed booking IDs.';

                        return $result;
                    }
                    if ($apply) {
                        foreach ($matches as $match) {
                            $booking = $match['booking'];
                            $booking->forceFill(['source' => 'hostex', 'hostex_stay_code' => $match['stay_code']]);
                            if ($booking->total_price !== null && ! in_array($booking->price_source, ['manual', 'import'], true)) {
                                $booking->price_source = 'manual'; // Pin the existing local price across subsequent pulls.
                            }
                            $booking->save();
                            $result['applied']++;
                        }
                    }

                    return $result;
                });
            });
        } catch (Throwable $exception) {
            $result['error'] = $exception instanceof HostexException ? $exception->getMessage() : 'Hostex reconciliation failed. No changes saved. Check configuration and retry.';

            return $result;
        }
    }

    private function attributes(Villa $villa, array $row, array $platforms): array
    {
        if ((string) ($row['property_id'] ?? '') !== (string) $villa->hostex_property_id
            || ! is_string($row['stay_code'] ?? null) || $row['stay_code'] === '' || mb_strlen($row['stay_code']) > 150
            || ! $this->validDate($row['check_in_date'] ?? null) || ! $this->validDate($row['check_out_date'] ?? null)
            || $row['check_out_date'] <= $row['check_in_date']) {
            throw new HostexException('Hostex returned an invalid stay identity, allocation or date. No booking changes saved.');
        }
        $status = match ($row['status'] ?? null) {
            'accepted' => BookingStatus::Confirmed,
            'cancelled', 'denied', 'timeout' => BookingStatus::Cancelled,
            'wait_accept' => BookingStatus::OnHold,
            'wait_pay' => BookingStatus::PendingPayments,
            default => throw new HostexException('Hostex returned an unsupported reservation status. No booking changes saved.'),
        };
        $slug = match ($row['channel_type'] ?? '') {
            'airbnb' => BookingPlatform::AIRBNB,
            'booking', 'bookingcom', 'booking.com' => BookingPlatform::BOOKING_COM,
            'direct', 'hostex', 'hostex_direct', 'booking_site' => BookingPlatform::DIRECT,
            default => BookingPlatform::OTHER,
        };
        if (! isset($platforms[$slug])) {
            throw new HostexException('The booking platform dictionary is missing. Seed the booking platforms first.');
        }
        $rate = $this->money($row['rates']['rate'] ?? null);
        $rawCommission = $row['rates']['commission'] ?? null;
        // Direct stays have no OTA commission when Hostex leaves it blank.
        // Keep any supplied amount subject to the normal currency validation.
        $commission = $slug === BookingPlatform::DIRECT
            && ($rawCommission === null || (is_array($rawCommission) && ($rawCommission['amount'] ?? null) === null))
            ? ['amount' => '0.00', 'currency' => $rate['currency']]
            : $this->money($rawCommission);
        $count = $row['number_of_guests'] ?? null;
        if ($count !== null && (! is_int($count) || $count < 0 || $count > 65535)) {
            throw new HostexException('Hostex returned an invalid guest count.');
        }
        $arrival = $row['check_in_details']['arrival_at'] ?? null;
        $arrivalTime = is_array($arrival) && is_int($arrival['hour'] ?? null) && is_int($arrival['minute'] ?? null)
            && $arrival['hour'] >= 0 && $arrival['hour'] < 24 && $arrival['minute'] >= 0 && $arrival['minute'] < 60
            ? sprintf('%02d:%02d:00', $arrival['hour'], $arrival['minute']) : null;
        $phone = preg_replace('/\D/', '', (string) ($row['guest_phone'] ?? ''));

        return [
            'villa_id' => $villa->id, 'platform_id' => $platforms[$slug], 'source' => 'hostex',
            'hostex_stay_code' => $row['stay_code'], 'hostex_status' => $row['status'],
            'booking_ref' => mb_substr((string) (($row['channel_id'] ?? '') ?: ($row['reservation_code'] ?? '')), 0, 100) ?: null,
            'guest_name' => mb_substr(trim((string) ($row['guest_name'] ?? '')), 0, 150) ?: null,
            'guest_count' => $count ?: null, 'phone_last4' => strlen($phone) >= 4 ? substr($phone, -4) : null,
            'check_in' => $row['check_in_date'], 'check_out' => $row['check_out_date'], 'arrival_time' => $arrivalTime,
            'status' => $status, 'cancelled_at' => $status === BookingStatus::Cancelled ? now() : null,
            'hostex_rate_amount' => $rate['amount'], 'hostex_rate_currency' => $rate['currency'],
            'hostex_commission_amount' => $commission['amount'], 'hostex_commission_currency' => $commission['currency'],
            // Use per-stay rate, never total_rate/payment which may repeat on multi-stay orders.
            'total_price' => $rate['currency'] === 'IDR' ? $rate['amount'] : null,
            'price_source' => $rate['currency'] === 'IDR' && $rate['amount'] !== null ? 'hostex' : null,
        ];
    }

    private function money(mixed $money): array
    {
        if (! is_array($money) || ! isset($money['amount'], $money['currency'])) {
            return ['amount' => null, 'currency' => null];
        }
        $currency = strtoupper((string) $money['currency']);
        if (! preg_match('/^[A-Z]{3}$/', $currency) || ! is_numeric($money['amount']) || ! is_finite((float) $money['amount'])
            || $money['amount'] < 0 || $money['amount'] > 9999999999999.99) {
            throw new HostexException('Hostex returned an invalid financial amount or currency.');
        }

        return ['amount' => number_format((float) $money['amount'], 2, '.', ''), 'currency' => $currency];
    }

    private function validDate(mixed $date): bool
    {
        if (! is_string($date) || ! preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/', $date)) {
            return false;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed && $parsed->format('Y-m-d') === $date;
    }
}

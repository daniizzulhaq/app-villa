<?php

namespace App\Services;

use App\Exceptions\HostexException;
use App\Models\Booking;
use App\Models\BookingPlatform;
use App\Enums\FeeBasis;
use App\Models\Income;
use App\Models\MonthlyReport;
use App\Models\Villa;
use App\Services\Finance\FinanceCalculator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HostexAllocationService
{
    public function __construct(private HostexClient $client) {}

    /**
     * Preview by default. Moves existing Hostex bookings; incomes stay put unless
     * $withIncome explicitly moves the stay's own automatic Hostex income, re-snapshotting
     * the target villa's management fee on the income's existing amounts.
     */
    public function reconcile(Villa $target, ?int $sourceId = null, bool $apply = false, ?string $from = null, ?string $to = null, array $archiveIcalIds = [], bool $withIncome = false): array
    {
        $result = ['entries' => [], 'archives' => [], 'eligible' => 0, 'conflicts' => 0, 'moved' => 0, 'incomes_moved' => 0, 'archived' => 0, 'error' => null];
        try {
            foreach ($archiveIcalIds as $id) {
                if (! is_int($id) || $id < 1) {
                    throw new HostexException('Archived iCal booking IDs must be positive integers.');
                }
            }
            $archiveIcalIds = array_values(array_unique($archiveIcalIds));
            if ($archiveIcalIds && (! $sourceId || $sourceId === $target->id)) {
                throw new HostexException('Archiving selected iCal bookings requires explicit, different target/source villa IDs.');
            }

            return Cache::store('file')->lock('hostex-sync', 300)->block(5, function () use ($target, $sourceId, $apply, $from, $to, $archiveIcalIds, $withIncome, $result) {
                if (config('propertyme.channel_manager_provider') !== 'hostex' || ! $target->hostex_property_id || ! $target->is_active) {
                    throw new HostexException('An active villa with a verified Hostex mapping is required.');
                }
                if ($apply && (! $sourceId || $sourceId === $target->id)) {
                    throw new HostexException('Applying allocation changes requires a different, explicit --from-villa=ID.');
                }
                if ($sourceId && ! Villa::whereKey($sourceId)->whereNotNull('hostex_property_id')->exists()) {
                    throw new HostexException('The source villa must exist and have a Hostex mapping.');
                }
                if (count($this->client->properties((int) $target->hostex_property_id)) !== 1) {
                    throw new HostexException('The target Hostex property was not found.');
                }
                $from ??= today($target->timezone)->subYear()->toDateString();
                $to ??= today($target->timezone)->addYear()->toDateString();
                $rows = $this->client->reservations((int) $target->hostex_property_id, $from, $to);
                foreach ($rows as $row) {
                    if (! is_string($row['stay_code']) || $row['stay_code'] === '' || mb_strlen($row['stay_code']) > 150) {
                        throw new HostexException('Hostex returned an invalid stay identity. No booking allocations changed.');
                    }
                }
                $codes = array_column($rows, 'stay_code');
                $candidates = Booking::withTrashed()->whereIn('hostex_stay_code', $codes)->get();
                $sourceVillas = Villa::withTrashed()->whereIn('id', $candidates->pluck('villa_id')->push($target->id)->unique())
                    ->get()->keyBy('id');
                $sourceStays = [];
                foreach ($sourceVillas as $source) {
                    if ($source->id === $target->id || $source->trashed() || ! $source->hostex_property_id
                        || (string) $source->hostex_property_id === (string) $target->hostex_property_id) {
                        continue;
                    }
                    if (count($this->client->properties((int) $source->hostex_property_id)) === 1) {
                        $sourceStays[$source->id] = array_fill_keys(array_column(
                            $this->client->reservations((int) $source->hostex_property_id, $from, $to), 'stay_code'), true);
                    }
                }
                $platforms = BookingPlatform::pluck('id', 'slug')->all();

                return DB::transaction(function () use ($target, $sourceId, $apply, $rows, $codes, $sourceVillas, $sourceStays, $platforms, $archiveIcalIds, $withIncome, $result) {
                    $villas = Villa::withTrashed()->whereIn('id', $sourceVillas->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $current = $villas->get($target->id);
                    if (! $current || $current->trashed() || ! $current->is_active
                        || (string) $current->hostex_property_id !== (string) $target->hostex_property_id) {
                        throw new HostexException('Villa mapping changed during allocation review. Retry the preview.');
                    }
                    if ($apply && $current->channels()->where('is_active', true)->whereNotNull('ical_url')->where('ical_url', '!=', '')->exists()) {
                        throw new HostexException('Disable the target villa\'s iCal imports before applying allocation changes.');
                    }
                    foreach ($sourceVillas as $source) {
                        if ((string) $villas->get($source->id)?->hostex_property_id !== (string) $source->hostex_property_id) {
                            throw new HostexException('Source mapping changed during allocation review. Retry the preview.');
                        }
                    }
                    $bookings = Booking::withTrashed()->whereIn('hostex_stay_code', $codes)->lockForUpdate()->get()->keyBy('hostex_stay_code');
                    $archives = Booking::withTrashed()->whereIn('id', $archiveIcalIds)->orderBy('id')->lockForUpdate()->get();
                    if ($archives->count() !== count($archiveIcalIds)) {
                        throw new HostexException('One of the selected iCal bookings was not found. No changes saved.');
                    }
                    $remoteRows = collect($rows)->keyBy('stay_code');
                    foreach ($archives as $legacy) {
                        if ($legacy->villa_id !== $current->id || $legacy->source !== 'ical' || $legacy->hostex_stay_code !== null) {
                            throw new HostexException("Booking #{$legacy->id} is not an iCal booking in the target villa. No changes saved.");
                        }
                        // This retires an explicitly selected feed record. A missing reference
                        // is allowed, but a different known reference is never guessed away.
                        $related = $bookings->filter(function ($booking) use ($legacy, $current, $sourceId, $remoteRows, $platforms) {
                            $row = $remoteRows->get($booking->hostex_stay_code);

                            return $booking->source === 'hostex' && ! $booking->trashed()
                                && in_array($booking->villa_id, [$sourceId, $current->id], true)
                                && $booking->platform_id === $legacy->platform_id
                                && $booking->check_in->equalTo($legacy->check_in) && $booking->check_out->equalTo($legacy->check_out)
                                && (! filled($legacy->booking_ref) || $legacy->booking_ref === $booking->booking_ref)
                                && ($platforms[$this->platformSlug($row['channel_type'] ?? '')] ?? null) === $booking->platform_id
                                && $booking->check_in->toDateString() === ($row['check_in_date'] ?? null)
                                && $booking->check_out->toDateString() === ($row['check_out_date'] ?? null)
                                && $booking->booking_ref === $this->reference($row);
                        });
                        if ($related->count() !== 1) {
                            throw new HostexException("iCal booking #{$legacy->id} does not have one matching Hostex stay by platform, dates and available reference. No changes saved.");
                        }
                        $hostex = $related->first();
                        $references = array_values(array_filter([$legacy->booking_ref, $hostex->booking_ref], fn ($ref) => filled($ref)));
                        $incomeExists = Income::withTrashed()->where(function ($q) use ($legacy, $hostex, $current, $references) {
                            $q->whereIn('booking_id', [$legacy->id, $hostex->id]);
                            if ($references) {
                                $q->orWhere(fn ($refs) => $refs->whereIn('villa_id', [$hostex->villa_id, $current->id])
                                    ->where('platform_id', $legacy->platform_id)->whereIn('booking_ref', $references));
                            }
                        })->exists();
                        if ($incomeExists) {
                            throw new HostexException("iCal booking #{$legacy->id} or its Hostex stay has linked or matching income. No changes saved.");
                        }
                        $result['archives'][] = [
                            'booking_id' => $legacy->id, 'villa_id' => $legacy->villa_id, 'hostex_booking_id' => $hostex->id,
                            'already_archived' => $legacy->trashed(),
                            'has_notes' => filled($legacy->notes), 'has_price' => $legacy->total_price !== null,
                        ];
                    }
                    $moves = [];
                    foreach ($rows as $row) {
                        $booking = $bookings->get($row['stay_code']);
                        if (! $booking || ($booking->source === 'hostex' && $booking->villa_id === $current->id && ! $booking->trashed())) {
                            continue;
                        }
                        $source = $villas->get($booking->villa_id);
                        $slug = $this->platformSlug($row['channel_type'] ?? '');
                        $ref = $this->reference($row);
                        $incomes = Income::withTrashed()->where(function ($query) use ($booking, $current) {
                            $query->where('booking_id', $booking->id)->orWhere('hostex_stay_code', $booking->hostex_stay_code);
                            if ($booking->booking_ref) {
                                $query->orWhere(fn ($q) => $q->whereIn('villa_id', [$booking->villa_id, $current->id])
                                    ->where('platform_id', $booking->platform_id)->where('booking_ref', $booking->booking_ref));
                            }
                        })->lockForUpdate()->get();
                        $incomeProblem = $withIncome ? $this->incomeProblem($booking, $current, $incomes) : null;
                        $uidCollision = filled($booking->ical_uid) && Booking::withTrashed()->where('villa_id', $current->id)
                            ->whereKeyNot($booking->id)->where('ical_uid', $booking->ical_uid)->exists();
                        $duplicate = Booking::withTrashed()->where('villa_id', $current->id)->whereKeyNot($booking->id)
                            ->whereNotIn('id', $archiveIcalIds)
                            ->where(function ($q) use ($booking) {
                                $q->whereRaw('1 = 0');
                                if ($booking->ical_uid) {
                                    $q->orWhere('ical_uid', $booking->ical_uid);
                                }
                                if ($booking->booking_ref) {
                                    $q->orWhere(fn ($refs) => $refs->where('platform_id', $booking->platform_id)->where('booking_ref', $booking->booking_ref));
                                }
                                $q->orWhere(fn ($legacy) => $legacy->where('source', '!=', 'hostex')
                                    ->where('platform_id', $booking->platform_id)
                                    ->whereDate('check_in', $booking->check_in->toDateString())
                                    ->whereDate('check_out', $booking->check_out->toDateString()));
                            })->exists();
                        $reason = match (true) {
                            $booking->trashed() => 'Booking is deleted; manual review required.',
                            $booking->source !== 'hostex' => 'The existing stay is not a Hostex booking.',
                            $booking->villa_id === $current->id => 'The stay already belongs to this villa; review its identity.',
                            $sourceId !== null && $booking->villa_id !== $sourceId => 'Current villa differs from the specified --from-villa.',
                            ! $source || $source->trashed() || ! $source->hostex_property_id => 'Source villa is deleted or has no verified Hostex mapping.',
                            ! array_key_exists($source->id, $sourceStays) => 'The source Hostex property could not be verified.',
                            isset($sourceStays[$source->id][$row['stay_code']]) => 'Stay still appears in the source Hostex property.',
                            $incomes->isNotEmpty() && ! $withIncome => 'Linked or matching income exists; review financial allocation first.',
                            $incomeProblem !== null => $incomeProblem,
                            $uidCollision => 'The target villa already has this iCal UID, including archives. Manual review required.',
                            $duplicate => 'The target villa already has a matching reference, legacy dates or iCal identity.',
                            ! isset($platforms[$slug]) || $booking->platform_id !== $platforms[$slug]
                                || $booking->booking_ref !== $ref
                                || $booking->check_in->toDateString() !== ($row['check_in_date'] ?? null)
                                || $booking->check_out->toDateString() !== ($row['check_out_date'] ?? null) => 'Platform, reference or dates differ from Hostex; review first.',
                            default => null,
                        };
                        $result['entries'][] = [
                            'booking_id' => $booking->id, 'from_villa' => $booking->villa_id, 'to_villa' => $current->id,
                            'check_in' => $booking->check_in->toDateString(), 'check_out' => $booking->check_out->toDateString(),
                            'incomes' => $incomes->count(), 'reason' => $reason,
                        ];
                        $result[$reason === null ? 'eligible' : 'conflicts']++;
                        if ($reason === null) {
                            $moves[] = [$booking, $withIncome ? $incomes : collect()];
                        }
                    }
                    if ($apply && $result['conflicts']) {
                        $result['error'] = 'Allocation conflicts found. No booking allocations changed. Review the listed booking IDs.';

                        return $result;
                    }
                    if ($apply) {
                        foreach ($archives as $legacy) {
                            if (! $legacy->trashed()) {
                                $legacy->delete();
                                $result['archived']++;
                            }
                        }
                        foreach ($moves as [$booking, $incomes]) {
                            $booking->forceFill(['villa_id' => $current->id])->save();
                            foreach ($incomes as $income) {
                                $this->moveIncome($income, $current);
                                $result['incomes_moved']++;
                            }
                            $result['moved']++;
                        }
                    }

                    return $result;
                });
            });
        } catch (Throwable $exception) {
            $result['error'] = $exception instanceof HostexException ? $exception->getMessage()
                : 'Hostex allocation check failed. No booking allocations changed. Check configuration and retry.';

            return $result;
        }
    }

    /** Only the stay's own automatic Hostex income, in unlocked months, can follow the booking. */
    private function incomeProblem(Booking $booking, Villa $target, $incomes): ?string
    {
        foreach ($incomes as $income) {
            if (! $income->isFromHostex() || $income->hostex_stay_code !== $booking->hostex_stay_code
                || $income->booking_id !== $booking->id || $income->villa_id !== $booking->villa_id) {
                return 'Income is manual or not tied to this exact stay; review financial allocation first.';
            }
            if (MonthlyReport::isLocked($booking->villa_id, $income->payment_date) || MonthlyReport::isLocked($target->id, $income->payment_date)) {
                return 'A final monthly report covers this income; unlock it before moving.';
            }
            if ($this->targetFee($target, $income)[1] === FeeBasis::Custom) {
                return 'The target villa uses a custom fee basis; record this income manually.';
            }
        }

        return null;
    }

    /** @return array{0: string, 1: FeeBasis} */
    private function targetFee(Villa $target, Income $income): array
    {
        $history = $target->feeOn($income->payment_date);

        return [(string) ($history?->fee_percentage ?? $target->fee_percentage), $history?->fee_basis ?? $target->fee_basis];
    }

    /** Keeps the income's amounts, ID, stay identity and archive state; only villa and fee snapshot change. */
    private function moveIncome(Income $income, Villa $target): void
    {
        [$percentage, $basis] = $this->targetFee($target, $income);
        $line = FinanceCalculator::incomeLine($income->gross_amount, $income->platform_fee, $income->other_deduction,
            $income->is_net_of_platform, $percentage, $basis);
        $income->forceFill([
            'villa_id' => $target->id, 'fee_percentage' => $percentage, 'fee_basis' => $basis,
            'net_revenue' => $line['net_revenue'], 'fee_base_amount' => $line['fee_base_amount'], 'fee_amount' => $line['fee_amount'],
        ])->save();
    }

    private function platformSlug(string $channel): string
    {
        return match ($channel) {
            'airbnb' => BookingPlatform::AIRBNB,
            'booking', 'bookingcom', 'booking.com' => BookingPlatform::BOOKING_COM,
            'direct', 'hostex', 'hostex_direct', 'booking_site' => BookingPlatform::DIRECT,
            default => BookingPlatform::OTHER,
        };
    }

    private function reference(array $row): ?string
    {
        return mb_substr((string) (($row['channel_id'] ?? '') ?: ($row['reservation_code'] ?? '')), 0, 100) ?: null;
    }
}

<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\EmptyLegBooking;
use App\Modelos\EmptyLegTermsAcceptance;
use App\Modelos\EmptyLegTermsVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EmptyLegTermsService
{
    public function active(): ?EmptyLegTermsVersion
    {
        $terms = EmptyLegTermsVersion::query()->where('status', 'active')->first();
        if (! $terms || ! $terms->approved_at || blank($terms->approval_reference)
            || ! hash_equals((string) $terms->content_sha256, hash('sha256', (string) $terms->content))) {
            return null;
        }

        return $terms;
    }

    public function acceptanceFor(EmptyLegBooking $booking): ?EmptyLegTermsAcceptance
    {
        $terms = $this->active();
        if (! $terms) return null;

        return EmptyLegTermsAcceptance::query()
            ->where('booking_id', $booking->id)
            ->where('user_id', $booking->client_id)
            ->where('terms_version_id', $terms->id)
            ->where('terms_sha256', $terms->content_sha256)
            ->first();
    }

    public function accept(int $clientId, int $bookingId, string $version, string $contentHash, string $idempotencyKey): EmptyLegTermsAcceptance
    {
        return DB::transaction(function () use ($clientId, $bookingId, $version, $contentHash, $idempotencyKey): EmptyLegTermsAcceptance {
            DB::table('users')->where('id', $clientId)->lockForUpdate()->first();
            $booking = EmptyLegBooking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $booking->client_id === $clientId, 404);
            $terms = EmptyLegTermsVersion::query()->where('status', 'active')->lockForUpdate()->first();
            abort_unless($terms && $terms->approved_at && filled($terms->approval_reference)
                && hash_equals((string) $terms->content_sha256, hash('sha256', (string) $terms->content)), 409, 'approved_terms_unavailable');
            abort_unless(hash_equals((string) $terms->version, $version)
                && hash_equals((string) $terms->content_sha256, $contentHash), 409, 'terms_version_changed');

            $keyHash = hash('sha256', $idempotencyKey);
            $existingByKey = EmptyLegTermsAcceptance::query()->where('idempotency_key_hash', $keyHash)->first();
            if ($existingByKey) {
                abort_unless((int) $existingByKey->booking_id === $bookingId
                    && (int) $existingByKey->user_id === $clientId
                    && (int) $existingByKey->terms_version_id === (int) $terms->id
                    && hash_equals((string) $existingByKey->terms_sha256, $contentHash), 409, 'idempotency_key_payload_mismatch');

                return $existingByKey;
            }

            $existing = EmptyLegTermsAcceptance::query()->where('booking_id', $bookingId)
                ->where('terms_version_id', $terms->id)->first();
            if ($existing) {
                abort_unless((int) $existing->user_id === $clientId
                    && hash_equals((string) $existing->terms_sha256, $contentHash), 409, 'terms_acceptance_conflict');

                return $existing;
            }

            abort_unless($booking->status->value === 'held' && (int) $booking->paid_minor === 0
                && $booking->expires_at?->isFuture(), 409, 'booking_not_accepting_terms');

            return EmptyLegTermsAcceptance::query()->create([
                'uuid' => (string) Str::uuid(),
                'booking_id' => $bookingId,
                'user_id' => $clientId,
                'terms_version_id' => $terms->id,
                'terms_sha256' => $terms->content_sha256,
                'accepted_at' => now('UTC'),
                'acceptance_method' => 'explicit_client_checkbox',
                'idempotency_key_hash' => $keyHash,
                'evidence' => ['explicit_acceptance' => true, 'channel' => 'client_app', 'terms_version' => $terms->version],
                'created_at' => now('UTC'),
            ]);
        }, 3);
    }
}

<?php

namespace App\Traits;

use App\Enums\UserRole;
use App\Events\DatasetDataChanged;
use App\Models\DatasetImport;
use App\Models\DatasetSource;
use App\Models\User;
use App\Notifications\DatasetImport\ReadyForReview;
use App\Notifications\DatasetImport\ReviewNotificationChannel;
use App\Services\MunicipalImportService;
use App\Support\MunicipalSnapshot;
use App\Support\OffstreetSnapshot;
use App\Support\SourceDescription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Staging, idempotent delivery identity and the review decision shared by every dataset target type.
 * The using class supplies format decoding, record validation, comparison and publication.
 */
trait StagesDatasetImports
{
    /** Bump when record validation or geometry derivation changes. */
    private const int RECORD_VALIDATION_VERSION = 1;

    /** @return array<string, mixed> */
    abstract protected function decodeSnapshot(string $json): array;

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    abstract protected function validateRecords(array $data, DatasetSource $source): array;

    /** @return array{rows: list<array<string, mixed>>, counts: array<string, int>, derivations: int, blockers: list<string>, token: string} */
    abstract public function review(DatasetImport $import, bool $lock = false): array;

    abstract protected function publish(DatasetImport $import, DatasetSource $source): void;

    /** @return array<string, mixed> */
    public function decodeDelivery(string $json): array
    {
        return $this->decodeSnapshot($json);
    }

    public function intake(string $json, User $actor, bool $automatic = false): DatasetImport
    {
        Gate::forUser($actor)->authorize('create', DatasetImport::class);

        return $this->stage($json, $actor, $this->decodeSnapshot($json), $automatic);
    }

    public function intakeFromStorage(string $json, string $dataset, string $deliveryId): DatasetImport
    {
        $data = $this->decodeSnapshot($json);
        if ($data['dataset'] !== $dataset || $data['delivery_id'] !== $deliveryId) {
            throw ValidationException::withMessages(['file' => 'Object identity does not match its contents.']);
        }

        return $this->stage($json, null, $data, true);
    }

    public function decide(DatasetImport $import, User $actor, string $decision, ?string $reason, string $reviewToken, bool $geometryReviewed = false): void
    {
        Gate::forUser($actor)->authorize('update', $import);
        DB::transaction(function () use ($import, $actor, $decision, $reason, $reviewToken, $geometryReviewed) {
            $source = DatasetSource::whereKey($import->dataset_source_id)->lockForUpdate()->firstOrFail();
            $import = DatasetImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            $import->setRelation('datasetSource', $source);
            if ($import->state !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'Deze levering is al beoordeeld.']);
            }
            if ($import->isSuperseded()) {
                throw ValidationException::withMessages(['decision' => 'Deze levering is vervangen door een nieuwere levering.']);
            }
            $exception = $decision === 'publish_snapshot_exception';
            $snapshot = ($decision === 'publish_snapshot' || $exception) && $this instanceof MunicipalImportService;
            if ($decision === 'publish' || $snapshot) {
                if (! $source->isApproved()) {
                    throw ValidationException::withMessages(['decision' => 'Keur de bron eerst goed.']);
                }
                $review = $snapshot ? $this->review($import, true, preview: true) : $this->review($import, true);
                if ($snapshot) {
                    $plan = $review['snapshot'] ?? null;
                    if (! $plan || ! hash_equals($plan['token'], $reviewToken)
                        || ($exception ? ! $plan['can_confirm_exception'] : $plan['reasons'] !== [])) {
                        throw ValidationException::withMessages(['decision' => 'Controleer de volledige levering en de uitzonderingen opnieuw.']);
                    }
                    if ($exception && trim((string) $reason) === '') {
                        throw ValidationException::withMessages(['reason' => 'Motiveer waarom je deze waarschuwingen accepteert.']);
                    }
                    $plan['exception_confirmed'] = $exception;
                } elseif ($review['blockers'] || ! hash_equals($review['token'], $reviewToken)) {
                    throw ValidationException::withMessages(['decision' => $review['blockers'] ?: ['De gegevens zijn veranderd. Bekijk de verschillen opnieuw.']]);
                }
                if ($review['derivations'] > 0 && ! $geometryReviewed) {
                    throw ValidationException::withMessages(['geometry_reviewed' => 'Bevestig dat je de afgeleide geometrieën hebt beoordeeld.']);
                }
                $import->publication_checks = [
                    ...($import->publication_checks ?? $this->publicationPolicy->assess($import, $source, $review)),
                    ...($snapshot ? ['snapshot' => $plan] : []),
                    'acknowledged_missing_ids' => array_values(array_map(fn (array $row): string => $row['current']['id'],
                        array_filter($review['rows'], fn (array $row): bool => $row['status'] === 'missing'))),
                ];
                $this->publishAccepted($import, $source, $actor, $reason, $plan ?? null);
            } elseif ($decision !== 'reject') {
                throw ValidationException::withMessages(['decision' => 'Ongeldige beslissing.']);
            }
            if ($decision === 'reject') {
                $import->forceFill(['state' => 'rejected', 'reviewed_by' => $actor->id, 'review_reason' => $reason, 'reviewed_at' => now()])->save();
                ReviewNotificationChannel::resolveSource($source);
            }
            DatasetDataChanged::dispatch('imports', $source->target_type);
        });
    }

    /** @param array<string, mixed> $data */
    private function stage(string $json, ?User $actor, array $data, bool $automatic): DatasetImport
    {
        $source = DatasetSource::where('code', $data['dataset'])->first();
        if (! $source || ! $source->isApproved()) {
            throw ValidationException::withMessages(['dataset' => 'Deze bron is nog niet ontdekt of goedgekeurd.']);
        }
        if (SourceDescription::approvalFingerprint($data['source']) !== SourceDescription::approvalFingerprint($source->description)) {
            throw ValidationException::withMessages(['source' => 'De bronbeschrijving wijkt af van de goedgekeurde bron. Keur de bron eerst opnieuw goed.']);
        }
        $fingerprint = hash('sha256', $json);
        $existing = DatasetImport::where('dataset_source_id', $source->id)->where('delivery_id', $data['delivery_id'])->first();
        if ($existing) {
            return $this->existingDelivery($existing, $fingerprint);
        }
        $configuration = $source->configuration();

        return DB::transaction(function () use ($source, $configuration, $data, $fingerprint, $actor, $automatic) {
            $source = DatasetSource::whereKey($source->id)->lockForUpdate()->firstOrFail();
            if (! $source->isApproved()) {
                throw ValidationException::withMessages(['dataset' => 'Deze bron is nog niet goedgekeurd.']);
            }
            $existing = DatasetImport::where('dataset_source_id', $source->id)->where('delivery_id', $data['delivery_id'])->first();
            if ($existing) {
                return $this->existingDelivery($existing, $fingerprint);
            }
            if (MunicipalSnapshot::fingerprint($source->configuration()) !== MunicipalSnapshot::fingerprint($configuration)) {
                throw ValidationException::withMessages(['dataset' => 'De datasetconfiguratie is gewijzigd. Lees het bestand opnieuw in.']);
            }

            $previous = $source->latestImport()->first([
                'dataset_imports.id', 'dataset_imports.state', 'dataset_imports.retrieved_at', 'dataset_imports.dataset_config',
                'dataset_imports.records', 'dataset_imports.identity_decisions', 'dataset_imports.publication_checks', 'dataset_imports.review_reason',
            ]);
            $sameContents = $previous !== null && $source->selection === $data['selection']
                && $data['format'] === ($source->target_type === 'municipal' ? MunicipalSnapshot::FORMAT : OffstreetSnapshot::FORMAT)
                && MunicipalSnapshot::fingerprint($previous->dataset_config) === MunicipalSnapshot::fingerprint($configuration)
                && $this->recordFingerprint(array_column($previous->records, 'source')) === $this->recordFingerprint($data['records']);
            if (! $sameContents) {
                $previous = null;
            }
            $reuseValidated = $sameContents && ($previous->publication_checks['intake_validation_version'] ?? null) === self::RECORD_VALIDATION_VERSION;
            $records = $reuseValidated ? $previous->records : $this->validateRecords($data, $source);

            $import = DatasetImport::create([
                'dataset_source_id' => $source->id, 'delivery_id' => $data['delivery_id'],
                'fingerprint' => $fingerprint, 'retrieved_at' => $data['retrieved_at'],
                'dataset_config' => $configuration, 'records' => $records, 'submitted_by' => $actor?->id,
            ])->refresh();
            $import->setRelation('datasetSource', $source);
            if ($sameContents && $previous->state === 'rejected' && $actor === null) {
                $import->forceFill([
                    'state' => 'rejected', 'reviewed_at' => now(), 'review_reason' => $previous->review_reason,
                    'publication_checks' => [
                        'reused_rejection_import_id' => $previous->publication_checks['reused_rejection_import_id'] ?? $previous->id,
                        'intake_validation_version' => self::RECORD_VALIDATION_VERSION,
                    ],
                ])->save();
                DatasetDataChanged::dispatch('imports', $source->target_type);

                return $import->unsetRelation('datasetSource');
            }
            if ($sameContents && $previous->state === 'pending' && $previous->identity_decisions !== null && $import->retrieved_at->gte($previous->retrieved_at)) {
                $import->forceFill(['identity_decisions' => $previous->identity_decisions])->save();
            }

            if ($automatic) {
                $review = $this->review($import, true);
                $checks = $this->publicationPolicy->assess($import, $source, $review);
                $checks['intake_validation_version'] = self::RECORD_VALIDATION_VERSION;
                $import->forceFill(['publication_checks' => $checks])->save();
                if ($checks['reasons'] === []) {
                    $this->publishAccepted($import, $source);
                    DatasetDataChanged::dispatch('imports', $source->target_type);

                    return $import->unsetRelation('datasetSource');
                }
            }

            if (! $import->isSuperseded()) {
                Notification::send(User::role(UserRole::ADMIN)->get(), (new ReadyForReview($import->id, $source->name))->afterCommit());
            }

            return $import->unsetRelation('datasetSource');
        });
    }

    private function publishAccepted(DatasetImport $import, DatasetSource $source, ?User $actor = null, ?string $reason = null, ?array $plan = null): void
    {
        if ($plan !== null && $this instanceof MunicipalImportService) {
            $this->publish($import, $source, $plan);
        } else {
            $this->publish($import, $source);
        }
        $source->last_published_retrieved_at = $import->retrieved_at;
        $source->save();
        $import->forceFill([
            'state' => 'published', 'publication_method' => $actor ? 'manual' : 'automatic',
            'reviewed_by' => $actor?->id, 'review_reason' => $reason, 'reviewed_at' => now(),
        ])->save();
        ReviewNotificationChannel::resolveSource($source);
    }

    /** @param list<array<string, mixed>> $records */
    private function recordFingerprint(array $records): string
    {
        usort($records, fn (array $left, array $right): int => strcmp($left['external_id'], $right['external_id']));

        return MunicipalSnapshot::fingerprint($records);
    }

    private function existingDelivery(DatasetImport $import, string $fingerprint): DatasetImport
    {
        if ($import->fingerprint !== $fingerprint) {
            throw ValidationException::withMessages(['delivery_id' => 'Deze leverings-ID is al gebruikt voor andere inhoud.']);
        }

        return $import;
    }
}

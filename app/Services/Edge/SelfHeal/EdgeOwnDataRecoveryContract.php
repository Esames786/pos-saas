<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — contract K9 between the self-heal (stream S3, the CONSUMER) and the appliance's own-data recovery
 * (stream S4, the IMPLEMENTER: App\Services\Edge\SelfHeal\EdgeOwnDataRecovery).
 *
 * "Own data" is what only this appliance holds and the Cloud cannot give back: unsynced outbox events, PIN credentials, local
 * customers, the edge_local_meta binding / authority fields, open local orders and shifts. The self-heal never moves a database
 * aside, and never declares a heal done, unless every one of these is provably kept (docs/plans/edge-branch-server-self-heal-
 * 2026-12-10.md §8 K5: "the heal never deletes an outbox event, a PIN credential, or a local customer that is not provably in the
 * journal or the backup").
 *
 * Resolution: EdgeSelfHealContext::ownDataRecovery() uses a container binding of THIS interface when one exists, otherwise the
 * S4 class above when it is present and implements this interface, otherwise EdgeOwnDataRecoveryUnavailable (which proves
 * nothing, so the heal only proceeds when there is nothing of the appliance's own to lose).
 */
interface EdgeOwnDataRecoveryContract
{
    /** The keys of the `counts` arrays below that the self-heal compares against its own census. */
    public const COUNT_OUTBOX_UNSYNCED = 'outbox_unsynced';
    public const COUNT_CREDENTIALS = 'credentials';
    public const COUNT_LOCAL_CUSTOMERS = 'local_customers';

    /**
     * While the OLD database is still readable (MySQL answers, schema present): export the appliance-only data into an encrypted
     * file under <data_root>/heal/. Never throws for a corrupt table; it is listed in unreadable_tables instead.
     *
     * @return array{ok: bool, file: ?string, counts: array<string,int>, unreadable_tables: list<string>, error?: ?string}
     */
    public function captureFromLiveDb(): array;

    /**
     * After a fresh schema + bootstrap: restore from $capturedFile when given, else from the newest good encrypted backup plus a
     * journal replay. Must be idempotent (a heal resumed after a power cut may call it twice). `missing` names every category it
     * could not prove complete (e.g. ['outbox_unsynced']); an empty list means everything the appliance owned is back.
     *
     * @return array{ok: bool, source: ?string, counts: array<string,int>, missing: list<string>, error?: ?string}
     */
    public function restoreInto(?string $capturedFile): array;

    /** Unsynced outbox events known from the journal (DB-independent); null when unknown (no journal). */
    public function unsyncedEventCount(): ?int;
}

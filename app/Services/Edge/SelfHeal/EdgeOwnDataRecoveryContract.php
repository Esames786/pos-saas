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
 * The self-heal does not trust the implementer's own bookkeeping alone: it counts the own data in the OLD database before
 * anything moves and counts it again in the REBUILT database after restoreInto(); fewer rows after than before = `unsafe`.
 *
 * Resolution: EdgeSelfHealContext::ownDataRecovery() uses a container binding of THIS interface when one exists, otherwise the
 * S4 class (which implements it), otherwise EdgeOwnDataRecoveryUnavailable (proves nothing: the heal only proceeds when there is
 * nothing of the appliance's own to lose).
 */
interface EdgeOwnDataRecoveryContract
{
    /** Category keys of the self-heal's census (capture counts may use these or the table names, see EdgeSelfHealService::ownCounts). */
    public const COUNT_OUTBOX_UNSYNCED = 'outbox_unsynced';
    public const COUNT_CREDENTIALS = 'credentials';
    public const COUNT_LOCAL_CUSTOMERS = 'local_customers';

    /**
     * While the OLD database is still readable: export the appliance-only data into an encrypted file under <data_root>/heal/.
     * Never throws for a corrupt table; it is listed in unreadable_tables instead. `counts` per category key or per table name
     * (edge_sync_outbox = UNSYNCED rows, edge_local_user_credentials, customers).
     *
     * @return array{ok: bool, file: ?string, counts: array<string,int>, unreadable_tables: list<string>, error?: ?string}
     */
    public function captureFromLiveDb(): array;

    /**
     * After a fresh schema + bootstrap: MERGE $capturedFile when given, else the newest good encrypted backup, then replay the
     * journal. Idempotent (a heal resumed after a power cut may call it twice); never deletes. `ok` false = something it was
     * given is not back; `missing` lists notes for a person (a skipped backup, torn journal lines, PINs of an older activation
     * generation to re-enrol, ...).
     *
     * @return array{ok: bool, source: ?string, counts: array, missing: list<string>, error?: ?string}
     */
    public function restoreInto(?string $capturedFile): array;

    /** Unsynced outbox events the appliance can vouch for without the old database (the journal); null when unknown. */
    public function unsyncedEventCount(): ?int;
}

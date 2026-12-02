<?php

namespace App\Modules\Audit\Support;

use Illuminate\Support\Facades\DB;

/**
 * The audit log's seals (D-057). Every minute the events not yet sealed are fingerprinted, in id order, together
 * with the last seal's hash, and the seal lists them; each seal so vouches for its events and for every seal before
 * it. The application's database role can only add rows here, as on the events; someone with more rights who
 * changes an event must also rewrite every later seal, which the head written off the server each night shows.
 */
final class AuditSeals
{
    public const VERSION = 1;

    /** The most events in one seal. */
    public const BATCH = 5000;

    /** How long an event may wait before the nightly check counts it as left unsealed. */
    public const GRACE = '1 hour';

    /** One application-wide lock, held by a sealing transaction only (a few milliseconds). */
    private const LOCK = 7_310_457;

    /**
     * An event's fingerprint (version 1): every column, in a fixed order, as JSON. The times are written in UTC with
     * microseconds, whatever the session's zone.
     */
    private const EVENT_HASH = <<<'SQL'
        encode(sha256(convert_to(json_build_array(
            e.id, e.event, e.category, e.actor_id, e.device_id, e.context, host(e.ip), e.related_ids,
            to_char(e.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US')
        )::text, 'UTF8')), 'hex')
        SQL;

    /** A seal's hash: the previous seal's hash, then each event's fingerprint in id order. */
    private const SEAL_HASH = 'encode(sha256(convert_to(%s || coalesce(string_agg('.self::EVENT_HASH.", '' ORDER BY e.id), ''), 'UTF8')), 'hex')";

    /** Seals what is waiting; returns how many seals were made. */
    public static function seal(): int
    {
        $made = 0;

        do {
            $count = DB::transaction(function (): int {
                DB::select('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);

                $last = DB::table('audit_seals')->orderByDesc('id')->first(['hash', 'events_count', 'scanned_from', 'sealed_at']);

                // Where unsealed events can still be: an event is written at most a day before its transaction
                // commits, so a day before the last seal; after a full seal, where that seal looked from.
                $scannedFrom = match (true) {
                    $last === null => null,
                    (int) $last->events_count === self::BATCH => $last->scanned_from,
                    default => DB::selectOne("SELECT ?::timestamptz - interval '1 day' AS t", [$last->sealed_at])->t,
                };

                $ids = DB::table('audit_events AS e')
                    ->when($scannedFrom !== null, fn ($q) => $q->where('e.created_at', '>=', $scannedFrom))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('audit_seal_items AS i')->whereColumn('i.event_id', 'e.id'))
                    ->orderBy('e.id')
                    ->limit(self::BATCH)
                    ->pluck('e.id')
                    ->all();

                if ($ids === []) {
                    return 0;
                }

                $seal = DB::selectOne(
                    'SELECT '.sprintf(self::SEAL_HASH, '?::text').' AS hash, min(e.created_at) AS first_at, max(e.created_at) AS last_at
                       FROM audit_events e WHERE e.id = ANY(?::uuid[])',
                    [$last->hash ?? '', '{'.implode(',', $ids).'}'],
                );

                $sealId = DB::table('audit_seals')->insertGetId([
                    'version' => self::VERSION,
                    'previous_hash' => $last?->hash,
                    'hash' => $seal->hash,
                    'events_count' => count($ids),
                    'first_event_at' => $seal->first_at,
                    'last_event_at' => $seal->last_at,
                    'scanned_from' => $scannedFrom,
                ]);

                foreach (array_chunk($ids, 1000) as $chunk) {
                    DB::table('audit_seal_items')->insert(array_map(fn (string $id) => ['event_id' => $id, 'seal_id' => $sealId], $chunk));
                }

                return count($ids);
            });

            $made += $count > 0 ? 1 : 0;
        } while ($count === self::BATCH);

        return $made;
    }

    /**
     * Recomputes every seal from its events and follows the chain.
     *
     * @return array{seals: int, events: int, broken: list<int>, unsealed: int, head: ?array{id: int, hash: string}}
     */
    public static function verify(): array
    {
        $seals = 0;
        $events = 0;
        $broken = [];
        $previous = null;
        $head = null;
        $after = 0;

        while (true) {
            $ids = DB::table('audit_seals')->where('id', '>', $after)->orderBy('id')->limit(500)->pluck('id')->all();

            if ($ids === []) {
                break;
            }

            $rows = DB::select(
                'SELECT s.id, s.hash, s.previous_hash, s.events_count, count(e.id) AS found, count(i.event_id) AS listed,
                        '.sprintf(self::SEAL_HASH, "coalesce(s.previous_hash, '')").' AS computed
                   FROM audit_seals s
                   LEFT JOIN audit_seal_items i ON i.seal_id = s.id
                   LEFT JOIN audit_events e ON e.id = i.event_id
                  WHERE s.id = ANY(?::bigint[])
                  GROUP BY s.id
                  ORDER BY s.id',
                ['{'.implode(',', $ids).'}'],
            );

            foreach ($rows as $row) {
                $seals++;
                $events += (int) $row->found;

                $intact = $row->computed === $row->hash
                    && (int) $row->found === (int) $row->events_count
                    && (int) $row->listed === (int) $row->events_count
                    && $row->previous_hash === $previous;

                if (! $intact) {
                    $broken[] = (int) $row->id;
                }

                $previous = $row->hash;
                $head = ['id' => (int) $row->id, 'hash' => $row->hash];
            }

            $after = end($ids);
        }

        $unsealed = (int) DB::table('audit_events AS e')
            ->whereRaw("e.created_at < now() - interval '".self::GRACE."'")
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('audit_seal_items AS i')->whereColumn('i.event_id', 'e.id'))
            ->count();

        return ['seals' => $seals, 'events' => $events, 'broken' => $broken, 'unsealed' => $unsealed, 'head' => $head];
    }
}

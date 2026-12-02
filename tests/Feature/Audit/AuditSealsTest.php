<?php

namespace Tests\Feature\Audit;

use App\Modules\Audit\Notifications\AuditChainBroken;
use App\Modules\Audit\Support\AuditSeals;
use App\Modules\Audit\Support\AuditTrail;
use App\Modules\Identity\Enums\StaffRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/** D-057: the device on every event, the address and device for `audit.view` only, the seals and their check. */
class AuditSealsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The head goes to a handler the test reads, not to the development machine's log.
        config(['logging.channels.seals' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
    }

    public function test_every_event_records_its_device_shown_with_the_address_to_audit_view_only(): void
    {
        $admin = $this->admin();
        $device = $this->approvedDevice($admin);
        $token = $this->loginThrough($device, $admin->username)->assertOk()->json('token');

        $this->withToken($token)->postJson(self::API.'/settings/holidays', ['name' => 'عطلة', 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-05'])->assertCreated();

        $this->assertSame(2, DB::table('audit_events')->where('device_id', $device->id)->count(), 'the login and the action');

        $this->withToken($token)->getJson(self::API.'/audit-events?device_id='.$device->id)->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.device.id', $device->id)
            ->assertJsonPath('data.0.device.label', $device->label)
            ->assertJsonPath('data.0.ip', '127.0.0.1');

        // Data entry reads the operations, without where they came from, and cannot ask by device.
        $this->app['auth']->forgetGuards();
        $entry = $this->staffUser();
        $this->actingAsStaff($entry)->getJson(self::API.'/audit-events')->assertOk()
            ->assertJsonPath('data.0.event', 'settings.holiday_added')
            ->assertJsonPath('data.0.ip', null)
            ->assertJsonPath('data.0.device', null);
        $this->getJson(self::API.'/audit-events?device_id='.$device->id)->assertUnprocessable()->assertJsonValidationErrors('device_id');
    }

    public function test_the_events_are_sealed_in_a_chain_that_the_nightly_check_recomputes(): void
    {
        $admin = $this->admin();
        AuditTrail::record('auth.login', $admin);
        AuditTrail::record('auth.logout', $admin);

        $this->assertSame(1, AuditSeals::seal());
        $this->assertSame(0, AuditSeals::seal(), 'nothing new to seal');

        AuditTrail::record('auth.login', $admin, ['n' => 2]);
        $this->assertSame(1, AuditSeals::seal());

        [$first, $second] = DB::table('audit_seals')->orderBy('id')->get()->all();
        $this->assertNull($first->previous_hash);
        $this->assertSame($first->hash, $second->previous_hash);
        $this->assertSame([2, 1], [(int) $first->events_count, (int) $second->events_count]);

        $result = AuditSeals::verify();
        $this->assertSame(['seals' => 2, 'events' => 3, 'broken' => [], 'unsealed' => 0], array_diff_key($result, ['head' => 0]));
        $this->assertSame($second->hash, $result['head']['hash']);
        $this->artisan('audit:verify')->assertSuccessful();
        $this->assertTrue(Log::channel('seals')->getLogger()->getHandlers()[0]->hasInfoThatContains('audit.chain_head'));

        // The chain cannot fork or be rewritten by the application.
        $this->assertDatabaseRefuses(fn () => DB::table('audit_seals')->insert([
            'version' => 1, 'previous_hash' => $first->hash, 'hash' => str_repeat('a', 64), 'events_count' => 1,
            'first_event_at' => now(), 'last_event_at' => now(),
        ]));
        $this->assertDatabaseRefuses(fn () => DB::table('audit_seals')->where('id', $first->id)->update(['hash' => str_repeat('b', 64)]));
        $this->assertDatabaseRefuses(fn () => DB::table('audit_seal_items')->delete());
    }

    public function test_an_event_changed_around_the_application_breaks_its_seal_and_is_told_to_the_auditors(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $manager = $this->staffUser(StaffRole::GeneralManager);
        $entry = $this->staffUser();
        $event = AuditTrail::record('auth.login', $admin, ['device_id' => 'x']);
        AuditSeals::seal();
        AuditTrail::record('auth.logout', $admin);
        AuditSeals::seal();

        // Someone with the database's full rights, around the guard.
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        DB::table('audit_events')->where('id', $event->id)->update(['context' => json_encode(['device_id' => 'y'])]);
        DB::statement("SET LOCAL session_replication_role = 'origin'");

        $result = AuditSeals::verify();
        $first = (int) DB::table('audit_seals')->min('id');
        $this->assertSame([$first], $result['broken'], 'the later seal still follows the first one');

        $this->artisan('audit:verify')->assertFailed();
        Notification::assertSentTo($admin, AuditChainBroken::class, fn ($n) => $n->details()['broken'] === 1 && $n->details()['seal_ids'] === [$first]);
        Notification::assertSentTo($manager, AuditChainBroken::class);
        Notification::assertNotSentTo($entry, AuditChainBroken::class);
        $this->assertDatabaseHas('audit_events', ['event' => 'audit.chain_check_failed', 'category' => 'security']);
    }

    public function test_an_event_the_sealing_missed_is_counted_by_the_nightly_check(): void
    {
        $admin = $this->admin();
        AuditTrail::record('auth.login', $admin);
        AuditSeals::seal();

        // Written three days ago and never sealed: outside where the sealing looks, inside the nightly count.
        DB::table('audit_events')->insert([
            'id' => '00000000-0000-4000-8000-000000000001', 'event' => 'auth.logout', 'category' => 'security',
            'actor_id' => $admin->id, 'context' => '{}', 'created_at' => now()->subDays(3),
        ]);
        AuditSeals::seal();

        $this->assertSame(1, AuditSeals::verify()['unsealed']);
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('The database accepted the write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}

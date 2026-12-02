<?php

namespace Tests\Feature\Identity;

use Tests\TestCase;

/** Feedback items 5 and 6, D-055: the server names its system and its modules without a token. */
class ServerInfoTest extends TestCase
{
    public function test_the_server_names_its_system_and_modules_without_a_token(): void
    {
        $this->getJson(self::API.'/server')->assertOk()
            ->assertExactJson(['data' => [
                'system' => 'hr',
                'name' => 'نظام إدارة القوى البشرية',
                'api_version' => 1,
                'modules' => ['audit', 'documents', 'employees', 'identity', 'imports', 'notifications', 'records', 'reports', 'settings'],
            ]]);
    }

    public function test_it_has_a_rate_limit_of_its_own(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson(self::API.'/server')->assertOk();
        }

        $this->getJson(self::API.'/server')->assertStatus(429);
        // The login's limits are separate: a challenge still answers.
        $this->postJson(self::API.'/auth/challenge', [])->assertStatus(422);
    }
}

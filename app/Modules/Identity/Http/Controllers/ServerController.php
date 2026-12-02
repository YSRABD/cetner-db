<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Providers\ModuleServiceProvider;
use Illuminate\Http\JsonResponse;

class ServerController extends Controller
{
    /** The system's name for this server's API, without a token. */
    public const SYSTEM = 'hr';

    /** The API's version, as in `/api/v1`. */
    public const API_VERSION = 1;

    /**
     * Which system answers at this address, before any device or account (feedback items 5 and 6, D-055): the
     * desktop app saves a server only when it is this system, and offers a module's screens only where it runs.
     * Public and cheap; its own rate limit, apart from the login's.
     *
     * @unauthenticated
     */
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            /** Always `hr`: the human-resources database, not the hiring system. */
            'system' => self::SYSTEM,
            'name' => 'نظام إدارة القوى البشرية',
            'api_version' => self::API_VERSION,
            /**
             * The modules this server runs, lower case: identity, audit, settings, employees, records,
             * notifications, documents, reports, imports.
             *
             * @var list<string>
             */
            'modules' => ModuleServiceProvider::names(),
        ]]);
    }
}

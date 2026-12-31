<?php

namespace Tests\Feature;

use Tests\TestCase;

class PayrollSmokeTest extends TestCase
{
    public function test_protected_endpoints_require_authentication(): void
    {
        foreach ([
            '/api/employees',
            '/api/pns/dashboard',
            '/api/pppk/dashboard',
            '/api/dashboard/executive',
            '/api/analytics/health',
        ] as $uri) {
            $this->getJson($uri)->assertStatus(401);
        }
    }

    public function test_removed_pppk_pw_endpoints_return_404(): void
    {
        foreach ([
            '/api/payments',
            '/api/thr/pppk-pw',
            '/api/gaji13/pppk-pw',
            '/api/bpjs-rekon',
            '/api/sumber-dana',
            '/api/reports/pppk-pw-monthly',
            '/api/settings/pppk-pw-estimation',
        ] as $uri) {
            $this->getJson($uri)->assertStatus(404);
        }
    }
}

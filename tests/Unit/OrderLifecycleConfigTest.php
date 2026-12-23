<?php

namespace Tests\Unit;

use Tests\TestCase;

final class OrderLifecycleConfigTest extends TestCase
{
    public function test_order_lifecycle_flags_are_loaded_under_the_key_the_application_reads(): void
    {
        $config = config('order_lifecycle');

        $this->assertIsArray($config);
        $this->assertArrayHasKey('recovery_enabled', $config);
        $this->assertArrayHasKey('combined_actions_enabled', $config);
        $this->assertIsBool($config['recovery_enabled']);
        $this->assertIsBool($config['combined_actions_enabled']);

        // The legacy hyphenated key must not be the only loaded shape: the
        // evaluator and lifecycle gateway read order_lifecycle.*.
        $this->assertNull(config('order-lifecycle'));
    }
}

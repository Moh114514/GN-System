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

    public function test_environment_templates_keep_lifecycle_flags_off_by_default(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['.env.example', '.env.testing.example', '.env.uat.example', '.env.production.example'] as $template) {
            $contents = (string) file_get_contents($root.'/'.$template);
            $this->assertStringContainsString('ORDER_LIFECYCLE_RECOVERY_ENABLED=false', $contents, $template);
            $this->assertStringContainsString('ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED=false', $contents, $template);
        }
    }
}

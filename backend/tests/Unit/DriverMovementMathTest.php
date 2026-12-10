<?php

namespace Tests\Unit;

use App\Services\Driver\MovementMath;
use PHPUnit\Framework\TestCase;

class DriverMovementMathTest extends TestCase
{
    public function test_jitter_gap_accuracy_and_speed_are_filtered(): void
    {
        $this->assertSame(0, MovementMath::meters(35, 36, 5, 35.00001, 36, 5, 15));
        $this->assertSame(111, MovementMath::meters(35, 36, 5, 35.001, 36, 5, 15));
        $this->assertNull(MovementMath::meters(35, 36, 5, 35.001, 36, 5, 91));
        $this->assertNull(MovementMath::meters(35, 36, 51, 35.001, 36, 5, 15));
        $this->assertNull(MovementMath::meters(35, 36, 5, 36, 36, 5, 15));
        $this->assertNull(MovementMath::meters(35, 36, 5, 35, 36, 5, 0));
    }

    public function test_only_unchanged_assignments_and_phases_receive_distance(): void
    {
        $before = [1 => ['phase' => 'assigned', 'assigned_at' => 'a'], 2 => ['phase' => 'picked_up', 'assigned_at' => 'b']];
        $after = [1 => ['phase' => 'picked_up', 'assigned_at' => 'a'], 2 => ['phase' => 'picked_up', 'assigned_at' => 'b'], 3 => ['phase' => 'assigned', 'assigned_at' => 'c']];
        $this->assertSame([2 => $after[2]], MovementMath::commonOrders($before, $after));
    }

    public function test_json_key_order_does_not_change_distance_attribution(): void
    {
        $assignment = '2026-12-10T08:00:00+00:00';
        $phaseAt = '2026-12-10T08:05:00+00:00';
        $state = ['phase' => 'picked_up', 'assigned_at' => $assignment, 'phase_at' => $phaseAt];
        // Simulate a JSON object returned with reordered keys by MySQL.
        $stored = json_decode(json_encode(['phase' => 'picked_up', 'phase_at' => $phaseAt, 'assigned_at' => $assignment], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotSame($state, $stored);

        $before = [1 => $stored, 2 => $stored, 3 => $stored, 4 => $stored, 5 => $stored, 6 => $stored];
        $after = [
            1 => $state,
            2 => $state,
            3 => array_replace($state, ['phase' => 'assigned']),
            4 => array_replace($state, ['assigned_at' => '2026-12-10T08:01:00+00:00']),
            5 => array_replace($state, ['phase_at' => '2026-12-10T08:06:00+00:00']),
            6 => array_replace($state, ['phase_at' => null]),
            7 => $state,
        ];

        $this->assertSame([1 => $state, 2 => $state], MovementMath::commonOrders($before, $after));
        $this->assertSame([], MovementMath::commonOrders([], $after));
        $this->assertSame([], MovementMath::commonOrders($before, []));
        $this->assertSame([], MovementMath::commonOrders([1 => ['phase_at' => '1']], [1 => ['phase_at' => 1]]));
    }
}

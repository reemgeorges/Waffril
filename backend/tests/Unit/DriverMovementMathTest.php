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
}

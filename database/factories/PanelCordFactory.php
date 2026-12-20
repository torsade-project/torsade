<?php

// torsade/database/factories/PanelCordFactory.php

namespace Database\Factories;

use App\Models\PanelCord;
use App\Models\PanelCordEnd;
use App\Models\PatchPanelPort;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * For tests only. A cord is nothing without its two ends: a test makes one
 * with between().
 *
 * @extends Factory<PanelCord>
 */
class PanelCordFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'color' => null,
            'description' => null,
        ];
    }

    /**
     * A cord between two ports of panels, laid from the first one.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function between(PatchPanelPort $first, PatchPanelPort $second, array $attributes = []): PanelCord
    {
        $cord = PanelCord::factory()->create($attributes);

        foreach ([1 => $first, 2 => $second] as $end => $port) {
            PanelCordEnd::query()->create(['panel_cord_id' => $cord->id, 'patch_panel_port_id' => $port->id, 'end' => $end]);
        }

        return $cord;
    }
}

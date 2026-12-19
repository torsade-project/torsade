<?php

// torsade/database/factories/TrunkFactory.php

namespace Database\Factories;

use App\Enums\LinkMedium;
use App\Enums\Status;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Models\TrunkLinkEnd;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * For tests only. A trunk is nothing without its two panels: a test makes
 * one with between(). Its name is drawn as "trunk-<number>": no test
 * writes a name of that form by hand.
 *
 * @extends Factory<Trunk>
 */
class TrunkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'trunk-'.fake()->unique()->numberBetween(1, 99999),
            'medium' => LinkMedium::Copper,
            'grade' => null,
            'capacity' => null,
            'length_m' => null,
            'description' => null,
            'status' => Status::Active,
        ];
    }

    /**
     * A trunk between two panels of a site, the first one at its end 1,
     * with links that join the ports of the numbers given, one for one.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int>  $links  The number of a port of the first panel, then of the second.
     */
    public static function between(PatchPanel $first, PatchPanel $second, array $attributes = [], array $links = []): Trunk
    {
        $first->loadMissing('room.floor.building');

        $trunk = Trunk::factory()->create([
            'site_id' => $first->siteId(),
            'panel_a_id' => $first->id,
            'panel_b_id' => $second->id,
            ...$attributes,
        ]);

        foreach ($links as $near => $far) {
            $link = TrunkLink::query()->create(['trunk_id' => $trunk->id]);

            foreach ([1 => [$first, $near], 2 => [$second, $far]] as $end => [$panel, $number]) {
                TrunkLinkEnd::query()->create([
                    'trunk_link_id' => $link->id,
                    'patch_panel_port_id' => PatchPanelPort::query()->where('patch_panel_id', $panel->id)->where('number', $number)->valueOrFail('id'),
                    'end' => $end,
                ]);
            }
        }

        return $trunk;
    }
}

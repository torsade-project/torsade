<?php

// torsade/app/Services/Network/CabledPath.php

namespace App\Services\Network;

use App\Enums\Status;
use App\Models\Jack;
use App\Models\PanelCord;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\TrunkLink;

/**
 * A cabled path, as App\Services\Network\CablingGraph follows it: from a
 * port of a device, or from a jack towards its panel, every element it goes
 * through in order, then where it ends, a port of another device or the
 * place where it stops.
 *
 * Its elements are the ports of panels, the jacks, the links of trunks and
 * the cords between panels. A patch cord and a jack cord are not among
 * them: they are what joins the first or the last element to a device.
 *
 * @phpstan-type Element PatchPanelPort|Jack|TrunkLink|PanelCord
 * @phpstan-type Step array{type: 'panel_port', id: int, name: string, panel_id: int, place: string}|array{type: 'jack', id: int, name: string, floor_id: int, place: string}|array{type: 'trunk', id: int, name: string, medium: string, places: array{0: string, 1: string}}
 */
final readonly class CabledPath
{
    /** It leads to a port of a device. */
    public const string PORT = 'port';

    /** It stops at a jack where nothing is plugged. */
    public const string JACK = 'jack';

    /** It stops at the front of a port of a panel without a cord. */
    public const string FRONT = 'front';

    /** It stops at the back of a port of a panel without a cable. */
    public const string BACK = 'back';

    /** Something retired cuts it. */
    public const string RETIRED = 'retired';

    /** It comes back to a port of a panel it has gone through. */
    public const string LOOP = 'loop';

    /**
     * @param  Port|null  $from  The port it starts from; null when it starts from a jack.
     * @param  list<Element>  $elements
     * @param  string  $end  How it ends: one of the constants above.
     * @param  Port|null  $to  The port it leads to, if any.
     * @param  string|null  $retired  The name of what is retired and cuts it, if anything.
     */
    public function __construct(
        public ?Port $from,
        public array $elements,
        public string $end,
        public ?Port $to = null,
        public ?string $retired = null,
    ) {}

    /**
     * The last element it goes through.
     *
     * @return Element|null
     */
    public function last(): PatchPanelPort|Jack|TrunkLink|PanelCord|null
    {
        return $this->elements[count($this->elements) - 1] ?? null;
    }

    /**
     * @return list<PatchPanelPort>
     */
    public function panelPorts(): array
    {
        return array_values(array_filter($this->elements, fn (object $element): bool => $element instanceof PatchPanelPort));
    }

    /**
     * @return list<Jack>
     */
    public function jacks(): array
    {
        return array_values(array_filter($this->elements, fn (object $element): bool => $element instanceof Jack));
    }

    /**
     * @return list<TrunkLink>
     */
    public function trunkLinks(): array
    {
        return array_values(array_filter($this->elements, fn (object $element): bool => $element instanceof TrunkLink));
    }

    /**
     * Whether it goes further than one port of a panel: through a trunk, or
     * through a cord between panels.
     */
    public function isLong(): bool
    {
        return count($this->panelPorts()) > 1;
    }

    /**
     * The jack it comes out of at its end, on the side of the desk: the one
     * the port it starts from serves, through the panels, whatever is
     * plugged into it.
     */
    public function servedJack(): ?Jack
    {
        $last = $this->last();

        return $last instanceof Jack && $last->status !== Status::Retired ? $last : null;
    }

    /**
     * How it is written, "PB-A 3 › R-01 › PB-B 3": each port of a panel,
     * each trunk and each jack by its name. A cord between panels has no
     * name: the two ports it joins follow each other.
     */
    public function through(): string
    {
        return self::named($this->elements);
    }

    /**
     * @param  list<Element>  $elements
     */
    public static function named(array $elements): string
    {
        return implode(' › ', self::names($elements));
    }

    /**
     * @param  list<Element>  $elements
     * @return list<string>
     */
    public static function names(array $elements): array
    {
        $names = [];

        foreach ($elements as $element) {
            $name = match (true) {
                $element instanceof PatchPanelPort => $element->name(),
                $element instanceof Jack => $element->label,
                $element instanceof TrunkLink => $element->trunk->name,
                default => null,
            };

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Its elements as the pages show them, each with its name, where it is
     * and what leads to its page. A trunk tells its type of cable, with its
     * grade, and the rooms of the two panels it joins.
     *
     * @return list<Step>
     */
    public function steps(): array
    {
        $steps = [];

        foreach ($this->elements as $index => $element) {
            if ($element instanceof PatchPanelPort) {
                $steps[] = [
                    'type' => 'panel_port',
                    'id' => $element->id,
                    'name' => $element->name(),
                    'panel_id' => $element->patch_panel_id,
                    'place' => $element->panel->room->path(),
                ];
            } elseif ($element instanceof Jack) {
                $steps[] = [
                    'type' => 'jack',
                    'id' => $element->id,
                    'name' => $element->label,
                    'floor_id' => $element->floor_id,
                    'place' => $element->floor->path(),
                ];
            } elseif ($element instanceof TrunkLink) {
                $steps[] = [
                    'type' => 'trunk',
                    'id' => $element->trunk->id,
                    'name' => $element->trunk->name,
                    'medium' => $element->trunk->mediumLabel(),
                    'places' => [$this->placeAt($index - 1), $this->placeAt($index + 1)],
                ];
            }
        }

        return $steps;
    }

    /**
     * The room of the port of a panel before or after a trunk; nothing when
     * the path is cut at the trunk.
     */
    private function placeAt(int $index): string
    {
        $element = $this->elements[$index] ?? null;

        return $element instanceof PatchPanelPort ? $element->panel->room->path() : '';
    }
}

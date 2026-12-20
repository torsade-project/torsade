<?php

// torsade/tests/Feature/Network/FaceplateBlockTest.php

namespace Tests\Feature\Network;

use App\Enums\FaceplateNumbering;
use App\Models\DeviceMember;
use App\Models\FaceplateBlock;
use App\Models\Port;
use Database\Factories\PortFactory;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the database itself guarantees of the settings of a faceplate,
 * whatever the application does: one block at most starts at a port, the
 * port is one of the member, the rows and their numbering make sense, and
 * a setting goes with its port or with its member.
 */
class FaceplateBlockTest extends NetworkTestCase
{
    private DeviceMember $member;

    /** @var list<Port> */
    private array $ports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = DeviceMember::factory()->primary()->create();
        $this->ports = PortFactory::series($this->member, 4);
    }

    private function arrange(Port $port, int $rows = 2, FaceplateNumbering $numbering = FaceplateNumbering::Rows, ?DeviceMember $member = null): FaceplateBlock
    {
        return FaceplateBlock::query()->create([
            'device_member_id' => ($member ?? $this->member)->id,
            'first_port_id' => $port->id,
            'row_count' => $rows,
            'numbering' => $numbering,
        ]);
    }

    public function test_a_setting_names_its_member_and_the_port_it_starts_at(): void
    {
        $setting = $this->arrange($this->ports[2])->refresh();

        $this->assertTrue($setting->member->is($this->member));
        $this->assertTrue($setting->firstPort->is($this->ports[2]));
        $this->assertSame(2, $setting->row_count);
        $this->assertSame(FaceplateNumbering::Rows, $setting->numbering);
    }

    public function test_one_block_at_most_starts_at_a_port(): void
    {
        $this->arrange($this->ports[0]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('faceplate_blocks_first_port_id_unique');

        $this->arrange($this->ports[0], 1, FaceplateNumbering::Columns);
    }

    public function test_a_block_starts_at_a_port_of_its_member(): void
    {
        $other = DeviceMember::factory()->create(['device_id' => $this->member->device_id, 'position' => 2]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('faceplate_blocks_first_port_id_device_member_id_foreign');

        $this->arrange($this->ports[0], member: $other);
    }

    /**
     * @return array<string, array{int, string, bool}>
     */
    public static function rows(): array
    {
        return [
            'one row' => [1, 'columns', true],
            'two rows numbered by columns' => [2, 'columns', true],
            'two rows numbered by rows' => [2, 'rows', true],
            'one row numbered by rows' => [1, 'rows', false],
            'no row' => [0, 'columns', false],
            'three rows' => [3, 'columns', false],
            'an unknown numbering' => [2, 'spiral', false],
        ];
    }

    #[DataProvider('rows')]
    public function test_the_database_checks_the_rows_and_their_numbering(int $rows, string $numbering, bool $accepted): void
    {
        $insert = fn (): bool => FaceplateBlock::query()->toBase()->insert([
            'device_member_id' => $this->member->id, 'first_port_id' => $this->ports[0]->id, 'row_count' => $rows, 'numbering' => $numbering,
        ]);

        if (! $accepted) {
            $this->expectException(QueryException::class);
            $this->expectExceptionMessage('faceplate_blocks_rows_check');
        }

        $this->assertTrue($insert());
        $this->assertDatabaseCount('faceplate_blocks', 1);
    }

    public function test_a_setting_goes_with_its_port_and_with_its_member(): void
    {
        $this->arrange($this->ports[0]);
        $this->arrange($this->ports[2]);

        $this->ports[2]->delete();

        $this->assertSame([$this->ports[0]->id], FaceplateBlock::query()->pluck('first_port_id')->all());

        $this->member->delete();

        $this->assertDatabaseCount('faceplate_blocks', 0);
    }
}

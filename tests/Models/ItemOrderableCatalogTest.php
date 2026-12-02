<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Item;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * The menu the sales agent's model reads, and the single-item lookup the order tickets and the agent
 * both use to check an id that came from a form.
 *
 * The catalogue of a real business is already in the shared test database, so assertions look at the
 * fixtures of this file (told apart by a name prefix) and never at the whole list.
 *
 * @internal
 */
final class ItemOrderableCatalogTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const PREFIX = 'ORDCAT-';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private Item $items;

    protected function setUp(): void
    {
        parent::setUp();

        $this->items = model(Item::class, false);
        $this->deleteFixtures();
    }

    protected function tearDown(): void
    {
        $this->deleteFixtures();

        parent::tearDown();
    }

    private function deleteFixtures(): void
    {
        $this->db->table('items')->like('name', self::PREFIX, 'after')->delete();
    }

    private function seed(string $suffix, array $override = []): int
    {
        $this->db->table('items')->insert($override + [
            'name'                  => self::PREFIX . $suffix,
            'category'              => 'Bebidas',
            'item_number'           => self::PREFIX . 'N' . $suffix,
            'cost_price'            => '0.00',
            'unit_price'            => '8000.00',
            'reorder_level'         => '0',
            'receiving_quantity'    => '1',
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'item_type'             => ITEM,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @return list<array>
     */
    private function ours(): array
    {
        return array_values(array_filter(
            $this->items->get_orderable_catalog(),
            static fn (array $row): bool => str_starts_with($row['name'], self::PREFIX),
        ));
    }

    public function testGetOrderableNowCarriesTheUnitAndTheCode(): void
    {
        $id = $this->seed('A', ['unit_of_measure' => 'kg']);

        $row = $this->items->get_orderable($id);

        $this->assertNotNull($row);
        $this->assertSame(self::PREFIX . 'A', $row['name']);
        $this->assertSame('kg', $row['unit_of_measure']);
        $this->assertSame(self::PREFIX . 'NA', $row['item_number']);
        // What it carried before is still there.
        $this->assertSame('8000.00', $row['unit_price']);
        $this->assertSame((string) ITEM, (string) $row['item_type']);
        $this->assertSame((string) $id, (string) $row['item_id']);
    }

    public function testGetOrderableStillRefusesWhatItRefusedBefore(): void
    {
        $deleted = $this->seed('DEL', ['deleted' => 1]);
        $typed   = $this->seed('AMT', ['item_type' => ITEM_AMOUNT_ENTRY]);

        $this->assertNull($this->items->get_orderable($deleted));
        $this->assertNull($this->items->get_orderable($typed));
        $this->assertNull($this->items->get_orderable(2147483000));
    }

    public function testTheCatalogueCarriesEveryField(): void
    {
        $id = $this->seed('A', ['unit_of_measure' => 'kg']);

        $rows = $this->ours();

        $this->assertCount(1, $rows);
        $this->assertSame(['item_id', 'name', 'category', 'unit_price', 'unit_of_measure', 'item_number', 'item_type'], array_keys($rows[0]));
        $this->assertSame((string) $id, (string) $rows[0]['item_id']);
        $this->assertSame('Bebidas', $rows[0]['category']);
        $this->assertSame('8000.00', $rows[0]['unit_price']);
        $this->assertSame('kg', $rows[0]['unit_of_measure']);
    }

    public function testTheCatalogueIsOrderedByItemId(): void
    {
        // Created out of alphabetical order on purpose: the order is the id, not the name.
        $c = $this->seed('C');
        $a = $this->seed('A');
        $b = $this->seed('B');

        $ids = array_map(static fn (array $row): int => (int) $row['item_id'], $this->ours());

        $this->assertSame([$c, $a, $b], $ids);

        $all    = array_map(static fn (array $row): int => (int) $row['item_id'], $this->items->get_orderable_catalog());
        $sorted = $all;
        sort($sorted);
        $this->assertSame($sorted, $all);
    }

    public function testTheCatalogueLeavesOutWhatTheTillCannotSellFromAPhrase(): void
    {
        $this->seed('OK');
        $this->seed('DEL', ['deleted' => 1]);
        $this->seed('AMT', ['item_type' => ITEM_AMOUNT_ENTRY]);
        $this->seed('TMP', ['item_type' => ITEM_TEMP]);
        $kit = $this->seed('KIT', ['item_type' => ITEM_KIT]);

        $names = array_column($this->ours(), 'name');
        sort($names);

        $this->assertSame([self::PREFIX . 'KIT', self::PREFIX . 'OK'], $names);
        $this->assertNotNull($this->items->get_orderable($kit));
    }

    public function testTheCatalogueAndTheSingleLookupAgree(): void
    {
        foreach (['A', 'B'] as $suffix) {
            $this->seed($suffix);
        }
        $this->seed('DEL', ['deleted' => 1]);

        foreach ($this->ours() as $row) {
            $this->assertNotNull($this->items->get_orderable((int) $row['item_id']), 'Everything in the catalogue is orderable.');
        }
    }
}

<?php

declare (strict_types = 1);

use PHPUnit\Framework\TestCase;
use Scaleum\Stdlib\Exceptions\EDatabaseError;
use Scaleum\Storages\PDO\Database;
use Scaleum\Storages\PDO\ModelAbstract;
use Scaleum\Storages\PDO\ModelData;

class ModelNaturalizationTest extends TestCase {
    private const RAW = ['123', '001', '0', '-0', '1e3', '+48', 'true', 'TRUE', 'false', 'FALSE', '1.50', '', 'обычный текст', null];
    private const TYPED = [123, '001', 0, 0, 1000.0, 48.0, true, true, false, false, 1.5, '', 'обычный текст', null];

    private Database $database;

    protected function setUp(): void {
        $this->database = new Database(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
        $this->database->setQuery('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, description TEXT, quantity INTEGER)')->execute();
        NaturalizationProduct::$connection = $this->database;
    }

    protected function tearDown(): void {
        NaturalizationProduct::$connection = null;
    }

    public function testModelDataConstructorAndSerialization(): void {
        $input = ['values' => self::RAW];
        $this->assertSame(['values' => self::TYPED], (new ModelData($input))->toArray());
        $data = new ModelData($input, false);
        $this->assertSame($input, (new ModelData(['nested' => $data]))->toArray()['nested']);
    }

    public function testLoadPreservesOrderTypesAndMissingKeys(): void {
        foreach ([...self::RAW, 42, false, 1.5, ['flag' => 'TRUE']] as $value) {
            $input = ['quantity' => '123', 'name' => $value, 'options' => self::RAW];
            $product = new NaturalizationProduct($this->database);
            $this->assertSame(['quantity' => 123, 'name' => $value, 'options' => self::TYPED], $product->load($input)->toArray());
            $this->assertSame($input, (new NaturalizationRaw($this->database))->load($input)->toArray());
        }
    }

    public function testDefaultAndInstanceIsolation(): void {
        $input = ['name' => 'false', 'quantity' => '123'];
        $raw   = new NaturalizationProduct($this->database);
        $raw->disableNaturalization();
        $this->assertSame($input, $raw->load($input)->toArray());
        $this->assertSame(['name' => 'false', 'quantity' => 123], (new NaturalizationProduct())->load($input)->toArray());
        $this->assertSame(['name' => false, 'quantity' => 123], (new NaturalizationParent())->load($input)->toArray());
    }

    public function testSettingsCannotBeChangedByInput(): void {
        $model = new NaturalizationProduct();
        $model->load(['naturalize' => false, 'naturalizeExclude' => ['quantity']]);
        $model->load(['quantity' => '123', 'name' => 'false']);
        $this->assertSame(123, $model->quantity);
        $this->assertSame('false', $model->name);
        $this->assertSame(false, $model->getData()->naturalize);
        $this->assertSame(['quantity'], $model->getData()->naturalizeExclude);
    }

    public function testBulkReadsUseTheCreatedInstanceSettings(): void {
        $this->database->getQueryBuilder()->insert('products', ['name' => '123']);
        $model = new class ($this->database) extends ModelAbstract {
            protected ?string $table = 'products';
            private array $excluded;

            protected function init(): void {
                $this->excluded = ['name'];
            }

            protected function naturalizeAttributes(array $attributes): array {
                $this->naturalizeExclude = $this->excluded;
                return parent::naturalizeAttributes($attributes);
            }

            public function useDefaultSettings(): void {
                $this->excluded = [];
            }
        };
        $model->useDefaultSettings();
        $this->assertSame(123, $model->find(1)->name);
        $this->assertSame('123', $model->findAll()[0]->name);
        $this->assertSame('123', $model->findAllBy(['id' => 1])[0]->name);
    }

    public function testFindAndFetch(): void {
        $model = new NaturalizationProduct($this->database);
        foreach (self::RAW as $index => $value) {
            $this->database->getQueryBuilder()->insert('products', ['id' => $index + 1, 'name' => $value, 'quantity' => 2]);
        }

        $this->assertSame('123', $model->find(1)->name);
        $this->assertSame('123', $model->findOneBy(['id' => 1])->name);
        $this->assertSame('123', NaturalizationProduct::fetch(1)->name);
        $this->assertSame('123', NaturalizationProduct::fetchOneBy(['id' => 1])->name);
        $this->assertSame(123, (new NaturalizationParent($this->database))->setRelationships(false)->find(1)->name);
        $this->assertSame('123', (new NaturalizationRaw($this->database))->find(1)->name);

        $conditions = ['quantity' => 2];
        foreach ([$model->findAll(), $model->findAllBy($conditions), NaturalizationProduct::fetchAll(), NaturalizationProduct::fetchAllBy($conditions)] as $rows) {
            $this->assertCount(count(self::RAW), $rows);
            foreach ($rows as $row) {
                $this->assertSame(self::RAW[$row->id - 1], $row->name);
            }
        }
    }

    public function testPartialUpdateAndDelete(): void {
        foreach ([['1e3', 'TRUE'], ['+48', 'false']] as [$name, $description]) {
            $product = new NaturalizationProduct($this->database);
            $product->load(['name' => $name, 'description' => $description, 'quantity' => '1']);
            $this->assertSame(1, $product->insert());
            $id = $product->getId();

            $loaded = NaturalizationProduct::fetch($id);
            $this->assertSame($name, $loaded->name);
            $this->assertSame($description, $loaded->description);
            $this->assertSame(1, $loaded->load(['quantity' => '2'])->update());

            $updated = NaturalizationProduct::fetch($id);
            $this->assertSame($name, $updated->name);
            $this->assertSame($description, $updated->description);
            $this->assertSame(2, $updated->quantity);
            $this->assertSame(1, $updated->delete());
            $this->assertTrue($updated->getData()->isEmpty());
        }
    }

    public function testRelationsAndHooks(): void {
        $parent = new NaturalizationParent($this->database);
        $child  = ['id' => '123', 'name' => '1e3', 'description' => 'TRUE'];
        $parent->load(['id' => '1', 'profile' => $child, 'items' => [$child]]);
        $this->assertSame(['id' => 1, 'profile' => $child, 'items' => [$child]], $parent->before);
        $this->assertSame(1, $parent->after);
        $this->assertSame('edited', $parent->name);
        $this->assertSame(['id' => 123, 'name' => '1e3', 'description' => 'TRUE'], $parent->profile->toArray());
        $this->assertSame($child, $parent->items[0]->toArray());

        $parent->load(['cancel' => 'true']);
        $this->assertSame(1, $parent->after);
        $this->assertFalse(isset($parent->cancel));
    }

    public function testDisabledParentDoesNotDisableNestedModels(): void {
        $parent = new class ($this->database) extends ModelAbstract {
            protected bool $naturalize = false;

            protected function getRelations(): array {
                return ['users' => ['model' => NaturalizationParent::class, 'type' => 'hasMany']];
            }
        };
        $parent->load(['id' => '1', 'users' => [['id' => '2', 'profile' => ['id' => '3', 'name' => '1e3']]]]);
        $this->assertSame('1', $parent->id);
        $this->assertSame(2, $parent->users[0]->id);
        $this->assertSame(['id' => 3, 'name' => '1e3'], $parent->users[0]->profile->toArray());
        $this->assertSame(1, $parent->users[0]->after);
    }

    public function testExistingRelationsAndNewItem(): void {
        $parent = new NaturalizationParent($this->database);
        $parent->load(['profile' => ['id' => 123], 'items' => [['id' => 123]]]);
        $profile = $parent->profile;
        $item    = $parent->items[0];
        $change  = ['id' => '123', 'name' => '+48'];
        $parent->load(['profile' => $change, 'items' => [$change, ['name' => 'false']]]);
        $this->assertSame($profile, $parent->profile);
        $this->assertSame($item, $parent->items[0]);
        $this->assertSame('+48', $profile->name);
        $this->assertSame($change, $item->toArray());
        $this->assertSame('false', $parent->items[1]->name);
    }

    public function testEmptyFactoryIsSafeBeforeInit(): void {
        $factory = new ReflectionMethod(ModelAbstract::class, 'createModelData');
        $this->assertTrue($factory->isFinal());
        $model = new class extends ModelAbstract {
            private bool $ready;

            protected function init(): void {
                $this->ready = $this->getData()->isEmpty();
            }

            protected function naturalizeAttributes(array $attributes): array {
                return $this->ready ? parent::naturalizeAttributes($attributes) : $attributes;
            }
        };
        $this->assertSame(123, $model->load(['id' => '123'])->id);
    }

    public function testUnsavedChildrenAreReusedOnceInOrder(): void {
        $parent = new NaturalizationParent($this->database);
        $parent->load(['items' => [['name' => 'first'], ['id' => 7], ['id' => null, 'name' => 'second']]]);
        [$first, $saved, $second] = $parent->items;
        $parent->load(['items' => [['id' => null, 'name' => '1e3'], ['name' => 'TRUE'], ['name' => '+48']]]);
        $this->assertCount(4, $parent->items);
        $this->assertSame([$first, $saved, $second], array_slice($parent->items, 0, 3));
        $this->assertSame('1e3', $first->name);
        $this->assertSame('TRUE', $second->name);
        $this->assertSame('+48', $parent->items[3]->name);
        $parent->load(['items' => [5 => ['name' => 'false']]]);
        $this->assertCount(4, $parent->items);
        $this->assertSame('false', $first->name);
    }

    public function testReloadBeforeInsertPersistsOneChild(): void {
        $this->database->setQuery('CREATE TABLE catalogs (id INTEGER PRIMARY KEY, name TEXT)')->execute();
        $this->database->setQuery('ALTER TABLE products ADD COLUMN catalog_id INTEGER')->execute();
        $catalog = new class ($this->database) extends ModelAbstract {
            protected ?string $table = 'catalogs';

            protected function getRelations(): array {
                return [
                    'products' => ['model' => NaturalizationProduct::class, 'type' => 'hasMany', 'foreign_key' => 'catalog_id'],
                ];
            }
        };
        $catalog->load(['name' => 'catalog', 'products' => [['name' => 'first', 'description' => 'TRUE']]]);
        $catalog->load(['products' => [['name' => '1e3']]]);
        $this->assertSame(1, $catalog->insert());
        $rows = NaturalizationProduct::fetchAllBy(['catalog_id' => $catalog->getId()]);
        $this->assertCount(1, $rows);
        $this->assertSame('1e3', $rows[0]->name);
        $this->assertSame('TRUE', $rows[0]->description);
    }

    public function testRepeatedKeysUseChildNaturalization(): void {
        foreach (self::RAW as $index => $id) {
            if ($id === null) {
                continue;
            }

            $parent = new NaturalizationParent($this->database);
            $parent->load(['profile' => ['id' => $id], 'products' => [['id' => $id]]]);
            $profile = $parent->profile;
            $product = $parent->products[0];
            $change  = ['id' => $id, 'name' => 'TRUE'];
            $parent->load(['profile' => $change, 'products' => [$change]]);
            $this->assertSame($profile, $parent->profile);
            $this->assertSame([$product], $parent->products);
            foreach ([$profile, $product] as $child) {
                $this->assertSame(['id' => self::TYPED[$index], 'name' => 'TRUE'], $child->toArray());
            }
        }
    }

    public function testExcludedPrimaryKeyUsesExactText(): void {
        $parent = new NaturalizationParent($this->database);
        $parent->profile = new class extends ModelAbstract {
            protected string $primaryKey = 'code';
            protected array $naturalizeExclude = ['code'];
        };
        $parent->profile->load(['code' => '1e3']);
        $parent->load(['profile' => ['code' => '1e3', 'quantity' => '123']]);
        $this->assertSame(['code' => '1e3', 'quantity' => 123], $parent->profile->toArray());
        $this->expectException(EDatabaseError::class);
        $parent->load(['profile' => ['code' => '1E3']]);
    }

    public function testRawKeysStayDistinctAndValidationPrecedesUpdates(): void {
        $parent = new NaturalizationParent($this->database);
        $parent->load(['items' => [['id' => '1e3', 'name' => 'original'], ['id' => 1000.0]]]);
        try {
            $parent->load(['items' => [['id' => '1e3', 'name' => 'changed'], ['id' => '1E3']]]);
            $this->fail('Disabled naturalization must preserve distinct text keys');
        } catch (EDatabaseError $error) {
            $this->assertSame('original', $parent->items[0]->name);
        }
    }

    public function testMismatchedKeysAreRejected(): void {
        foreach (['profile', 'items'] as $key) {
            $parent = new NaturalizationParent($this->database);
            $parent->load(['profile' => ['id' => 123], 'items' => [['id' => 123]]]);
            foreach (['124', '0123', true] as $id) {
                try {
                    $parent->load([$key => $key === 'items' ? [['id' => $id]] : ['id' => $id]]);
                    $this->fail("Unexpected key accepted for $key");
                } catch (EDatabaseError $error) {
                    $this->assertNotEmpty($error->getMessage());
                }
            }
        }
    }
}

class NaturalizationProduct extends ModelAbstract {
    protected ?string $table = 'products';
    protected array $naturalizeExclude = ['name', 'description'];
    public static ?Database $connection = null;

    protected static function getInstance(): static {
        return new static(self::$connection);
    }

    public function disableNaturalization(): void {
        $this->naturalize = false;
    }
}

class NaturalizationRaw extends NaturalizationProduct {
    protected bool $naturalize = false;
}

class NaturalizationParent extends ModelAbstract {
    protected ?string $table = 'products';
    public array $before = [];
    public int $after = 0;

    protected function getRelations(): array {
        return [
            'profile'  => ['model' => NaturalizationProduct::class, 'type' => 'hasOne'],
            'items'    => ['model' => NaturalizationRaw::class, 'type' => 'hasMany'],
            'products' => ['model' => NaturalizationProduct::class, 'type' => 'hasMany'],
        ];
    }

    protected function beforeLoad(array &$input) {
        $this->before = $input;
        $input['name'] ??= 'edited';
        return ! ($input['cancel'] ?? false);
    }

    protected function afterLoad() {
        $this->after++;
    }
}

<?php

namespace AmeiseTests\Support;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Je Test eine frische SQLite-Datenbank, ein leeres Storage-Verzeichnis und
 * zurückgesetzte Stubs.
 */
abstract class TestCase extends BaseTestCase
{
    /** @var Capsule */
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        TestEnvironment::$storage = sys_get_temp_dir() . '/ameise-tests-' . bin2hex(random_bytes(6));
        mkdir(TestEnvironment::$storage, 0777, true);
        TestEnvironment::$config = [
            'ameisemodule.ameise_log_status' => false,
            'ameisemodule.ameise_mode' => 'test',
            'ameisemodule.ameise_excluded_senders' => '',
        ];
        TestEnvironment::$user = null;

        $app = new TestApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        TestEnvironment::$app = $app;

        $this->db = new Capsule($app);
        // AMEISE_TEST_STRINGIFY=1 liefert Zahlen als Strings — so wie PDO unter
        // PHP 7.x/8.0 (und damit FreeScout dort). Ab PHP 8.1 kommen Ganzzahlen.
        $this->db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'options' => getenv('AMEISE_TEST_STRINGIFY') ? [\PDO::ATTR_STRINGIFY_FETCHES => true] : [],
        ]);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->schema());
        $app->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));

        \App\Option::$values = [];
        \Helper::$logs = [];
        \GuzzleHttp\Client::$responses = [];
        \GuzzleHttp\Client::$calls = [];
        \Modules\AmeiseModule\Jobs\ArchiveThreadsJob::$dispatched = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->removeDirectory(TestEnvironment::$storage);
        parent::tearDown();
    }

    /**
     * Legt die Tabellen an, die das Modul von FreeScout voraussetzt, und
     * führt die Migrationen des Moduls aus.
     */
    protected function migrate(): void
    {
        $schema = $this->db->schema();
        $schema->create('users', function ($table) {
            $table->increments('id');
            $table->string('timezone')->default('Europe/Berlin');
        });
        $schema->create('conversations', function ($table) {
            $table->increments('id');
            $table->integer('type')->default(1);
            $table->integer('mailbox_id')->default(1);
            $table->string('customer_email')->nullable();
            $table->string('subject')->nullable();
            $table->integer('status')->default(1);
            $table->integer('user_id')->nullable();
        });
        $schema->create('threads', function ($table) {
            $table->increments('id');
            $table->integer('conversation_id');
            $table->integer('type');
            $table->integer('state')->default(\App\Thread::STATE_PUBLISHED);
            $table->string('from')->nullable();
            $table->text('body')->nullable();
        });

        foreach (self::migrationClasses() as $class) {
            (new $class())->up();
        }
    }

    /**
     * Klassen der Modul-Migrationen in Dateireihenfolge. Die Dateien lassen
     * sich je Prozess nur einmal laden, deshalb wird die Zuordnung gemerkt.
     */
    private static function migrationClasses(): array
    {
        static $classes = null;
        if ($classes !== null) {
            return $classes;
        }

        $classes = [];
        foreach (glob(__DIR__ . '/../../Database/Migrations/*.php') as $file) {
            $before = get_declared_classes();
            require_once $file;
            foreach (array_diff(get_declared_classes(), $before) as $class) {
                if (is_subclass_of($class, \Illuminate\Database\Migrations\Migration::class)) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    private function removeDirectory($dir): void
    {
        if (!$dir || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

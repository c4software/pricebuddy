<?php

namespace Tests\Feature\Commands;

use App\Console\Commands\InitDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InitDatabaseTest extends TestCase
{
    protected string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'pricebuddy').'.sqlite';
        touch($this->file);
    }

    protected function tearDown(): void
    {
        DB::purge('vacuum_test');
        @unlink($this->file);

        parent::tearDown();
    }

    protected function useConnection(?string $autoVacuum): void
    {
        DB::purge('vacuum_test');
        Config::set('database.connections.vacuum_test', array_merge(config('database.connections.sqlite'), [
            'database' => $this->file,
            'pragmas' => array_filter(['auto_vacuum' => $autoVacuum]),
        ]));
        Config::set('database.default', 'vacuum_test');
    }

    public function test_existing_database_is_converted_to_auto_vacuum()
    {
        // Une base existante, créée sans auto_vacuum.
        $this->useConnection(null);
        Artisan::call(InitDatabase::COMMAND);
        $this->assertSame(0, (int) DB::scalar('pragma auto_vacuum'));

        // Au démarrage suivant avec DB_AUTO_VACUUM=FULL, le fichier est reconstruit.
        $this->useConnection('FULL');
        Artisan::call(InitDatabase::COMMAND);

        $this->useConnection(null);
        $this->assertSame(1, (int) DB::scalar('pragma auto_vacuum'));
    }
}

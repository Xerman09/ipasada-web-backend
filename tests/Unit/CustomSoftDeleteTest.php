<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use App\Models\SystemConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function captureSql(callable $callback): array
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        $callback();

        return $queries;
    }

    public function test_delete_issues_update_not_sql_delete(): void
    {
        $config = SystemConfiguration::create(['key' => 'TEST_KEY', 'value' => '1']);

        $queries = $this->captureSql(fn () => $config->delete());

        $this->assertNotEmpty(array_filter($queries, fn ($q) => str_starts_with($q, 'update') && str_contains($q, 'is_delete')));
        $this->assertEmpty(array_filter($queries, fn ($q) => str_starts_with($q, 'delete')));

        $this->assertDatabaseHas('system_configurations', ['id' => $config->id, 'is_delete' => 1]);
        $this->assertNotNull(DB::table('system_configurations')->where('id', $config->id)->value('deleted_at'));
        $this->assertTrue($config->isTrashedRecord());
    }

    public function test_deleted_records_are_hidden_from_standard_queries(): void
    {
        $kept = SystemConfiguration::create(['key' => 'KEEP', 'value' => '1']);
        $gone = SystemConfiguration::create(['key' => 'GONE', 'value' => '1']);
        $gone->delete();

        $this->assertSame([$kept->id], SystemConfiguration::pluck('id')->all());
        $this->assertNull(SystemConfiguration::find($gone->id));
        $this->assertCount(2, SystemConfiguration::withTrashedRecords()->get());
        $this->assertSame([$gone->id], SystemConfiguration::onlyTrashedRecords()->pluck('id')->all());
    }

    public function test_deleted_by_records_the_authenticated_user(): void
    {
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $target = User::factory()->create();

        $this->actingAs($admin);
        $target->delete();

        $row = DB::table('users')->where('id', $target->id)->first();
        $this->assertSame(1, (int) $row->is_delete);
        $this->assertSame($admin->id, $row->deleted_by);
    }

    public function test_mass_delete_through_query_builder_is_also_soft(): void
    {
        SystemConfiguration::create(['key' => 'A', 'value' => '1']);
        SystemConfiguration::create(['key' => 'B', 'value' => '1']);

        $queries = $this->captureSql(fn () => SystemConfiguration::where('key', 'A')->delete());

        $this->assertEmpty(array_filter($queries, fn ($q) => str_starts_with($q, 'delete')));
        $this->assertSame(2, DB::table('system_configurations')->count());
        $this->assertSame(['B'], SystemConfiguration::pluck('key')->all());
    }

    public function test_restore_record_brings_it_back(): void
    {
        $config = SystemConfiguration::create(['key' => 'RESTORE_ME', 'value' => '1']);
        $config->delete();

        SystemConfiguration::withTrashedRecords()->find($config->id)->restoreRecord();

        $this->assertNotNull(SystemConfiguration::find($config->id));
        $this->assertDatabaseHas('system_configurations', ['id' => $config->id, 'is_delete' => 0, 'deleted_at' => null]);
    }
}

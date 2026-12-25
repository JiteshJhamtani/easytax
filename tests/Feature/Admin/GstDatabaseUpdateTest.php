<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->withoutVite();
    $this->url = 'https://uat.easytax.live/admin/settings/gst-database-update';
    config(['app.url' => 'https://uat.easytax.live']);
});

it('restricts the browser update to active full admins on the configured UAT host', function (): void {
    $this->get($this->url)->assertRedirect();
    foreach (['AGENT', 'SUB-ADMIN'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]))->post($this->url, ['apply' => 1])->assertForbidden();
    }
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'is_active' => true]));
    $this->post($this->url)->assertStatus(422);
    config(['app.url' => 'https://b2b.easytax.live']);
    $this->post($this->url, ['apply' => 1])->assertNotFound();
});

it('applies only the two GST migrations once via an explicit post', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'is_active' => true]));
    $original = DB::getDefaultConnection();
    config(['database.connections.gst_sandbox' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'cache.default' => 'array']);
    try {
        DB::setDefaultConnection('gst_sandbox');
        Schema::clearResolvedInstance('db.schema');
        Schema::create('applications', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        $this->get($this->url)->assertOk()->assertSee('Apply pending GST migrations');
        expect(Schema::hasTable('gst_reminders'))->toBeFalse();
        foreach ([1, 2] as $attempt) {
            $this->post($this->url, ['apply' => 1])->assertOk()->assertSee('Open GST reminders');
            expect(DB::table('migrations')->count())->toBe(2);
        }
    } finally {
        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        DB::purge('gst_sandbox');
    }
});

<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\Permissions\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SettingsMissingPreferenceTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_still_open_when_the_preference_table_is_missing(): void
    {
        [$club, $director] = $this->clubWithDirector();
        Schema::drop('user_notification_preferences');

        $this->actingAs($director)
            ->get("/app/{$club->slug}/settings")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Organizations/Settings')
                ->where('alertPreferences.documents', true)
                ->where('alertPreferences.birthdays', true));

        $this->actingAs($director)
            ->put("/app/{$club->slug}/avisos-personales", [
                'documents' => false,
                'birthdays' => true,
            ])
            ->assertSessionHasErrors('documents');
    }

    /**
     * @return array{0: Organization, 1: User}
     */
    private function clubWithDirector(): array
    {
        $permissions = app(PermissionService::class);
        $permissions->syncCatalog();

        $club = Organization::factory()->create(['slug' => 'amm-ajustes']);
        $permissions->createOrganizationRoles($club);

        $director = User::factory()->create();
        $role = Role::query()->where('organization_id', $club->id)->where('slug', 'director')->firstOrFail();
        $permissions->assignRole($club, $director, $role);

        return [$club, $director];
    }
}

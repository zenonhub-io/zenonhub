<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses()->group('hub-export');

test('an admin sees the export action and downloads the zip', function () {
    Role::findOrCreate('admin');
    $admin = User::factory()->create()->assignRole('admin');
    $this->actingAs($admin);
    Log::spy();

    Livewire::test(ListUsers::class)
        ->assertActionVisible('export_for_new_hub')
        ->callAction('export_for_new_hub')
        ->assertFileDownloaded('zenonhub-export-' . now()->format('Y-m-d') . '.zip');

    Log::shouldHaveReceived('info')->once()->with('Hub export downloaded.', ['user_id' => $admin->id]);
});

test('a user without the admin role does not see the action', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(ListUsers::class)->assertActionHidden('export_for_new_hub');
});

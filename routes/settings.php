<?php

use App\Http\Controllers\Settings\InstanceProjectController;
use App\Http\Controllers\Settings\InstanceUserController;
use App\Http\Controllers\Settings\McpTokenController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');

    Route::get('settings/projects', [InstanceProjectController::class, 'index'])->name('instance-projects.index');
    Route::patch('settings/projects/{project:id}/transfer', [InstanceProjectController::class, 'transfer'])->name('instance-projects.transfer');

    Route::get('settings/users', [InstanceUserController::class, 'index'])->name('instance-users.index');
    Route::post('settings/users', [InstanceUserController::class, 'store'])->middleware('throttle:10,1')->name('instance-users.store');
    Route::delete('settings/users/teams/{team:id}/members/{user}', [InstanceUserController::class, 'removeMembership'])->name('instance-users.memberships.destroy');
    Route::post('settings/users/teams/{team:id}/transfer-ownership/{user}', [InstanceUserController::class, 'transferOwnership'])->name('instance-users.transfer-ownership');
    Route::delete('settings/users/{user}', [InstanceUserController::class, 'destroy'])->name('instance-users.destroy');
    Route::post('settings/users/{user}/resend-setup', [InstanceUserController::class, 'resendSetup'])->middleware('throttle:6,1')->name('instance-users.resend-setup');
    Route::post('settings/users/{user}/memberships', [InstanceUserController::class, 'addMembership'])->name('instance-users.memberships.store');

    Route::get('settings/mcp-tokens', [McpTokenController::class, 'index'])->name('mcp-tokens.index');
    Route::post('settings/mcp-tokens', [McpTokenController::class, 'store'])->name('mcp-tokens.store');
    Route::delete('settings/mcp-tokens/{token}', [McpTokenController::class, 'destroy'])->name('mcp-tokens.destroy');

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::get('settings/teams/{team}', [TeamController::class, 'edit'])->name('teams.edit');
        Route::patch('settings/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::delete('settings/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('settings/teams/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');

        Route::post('settings/teams/{team}/members', [TeamMemberController::class, 'store'])->middleware('throttle:10,1')->name('teams.members.store');
        Route::post('settings/teams/{team}/members/{user}/resend-setup', [TeamMemberController::class, 'resendSetup'])->middleware('throttle:6,1')->name('teams.members.resend-setup');
        Route::post('settings/teams/{team}/members/{user}/transfer-ownership', [TeamMemberController::class, 'transferOwnership'])->name('teams.members.transfer-ownership');
        Route::patch('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
        Route::delete('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');

        Route::post('settings/teams/{team}/invitations', [TeamInvitationController::class, 'store'])->name('teams.invitations.store');
        Route::delete('settings/teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');
    });
});

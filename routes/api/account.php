<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanyMemberController;
use App\Http\Controllers\Api\EmployeeController;
use Illuminate\Support\Facades\Route;

// Authenticated user and active company.
Route::get('/me', [AuthController::class, 'me']);

// Any signed-in user replaces their own password (and ends a provisional one).
Route::post('/me/password', [AuthController::class, 'changePassword']);

// SEC-02: revoke the current token server-side (the client also clears its local copy).
Route::post('/logout', [AuthController::class, 'logout']);

// The active company's fiscal data: its CUIT is the receiver of its providers' documents.
Route::patch('/company/fiscal-data', [CompanyController::class, 'updateFiscalData'])->middleware('permission:settings.company.write');

// "Usuarios y permisos": members of the active company, invitations, roles and single grants.
Route::controller(CompanyMemberController::class)
    ->prefix('company')
    ->middleware('permission:settings.users.manage')
    ->group(function (): void {
        Route::get('/members', 'index');
        Route::get('/access-catalog', 'catalog');
        Route::post('/members', 'store');
        Route::patch('/members/{id}/role', 'changeRole')->whereNumber('id');
        Route::delete('/members/{id}', 'destroy')->whereNumber('id');
        Route::post('/members/{id}/permissions', 'grant')->whereNumber('id');
        Route::delete('/members/{id}/permissions/{grantId}', 'revokeGrant')->whereNumber(['id', 'grantId']);
        Route::post('/invitations', 'invite');
        Route::delete('/invitations/{id}', 'revokeInvitation')->whereNumber('id');
    });

// "Personal": the active company's employees, with or without access to the system.
Route::get('/company/employees', [EmployeeController::class, 'index'])->middleware('permission:settings.staff.view');
// Selector (open to every member): who a task is scheduled for.
Route::get('/employees/options', [EmployeeController::class, 'options']);

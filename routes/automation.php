<?php

use App\Http\Controllers\StandApiController;
use App\Mcp\StandServer;
use App\Services\Automation\Action;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('mcp', StandServer::class);

Route::prefix('v1')->group(function () {
    Route::get('station', StandApiController::class)->defaults('action', Action::Station);
    Route::get('modules', StandApiController::class)->defaults('action', Action::Modules);
    Route::get('modules/{serial}', StandApiController::class)->defaults('action', Action::Module);
    Route::get('projects', StandApiController::class)->defaults('action', Action::Projects);
    Route::get('images', StandApiController::class)->defaults('action', Action::Images);
    Route::get('switches', StandApiController::class)->defaults('action', Action::Switches);
    Route::get('switches/{switch_id}/ports', StandApiController::class)->defaults('action', Action::Ports);
    Route::get('usb', StandApiController::class)->defaults('action', Action::UsbStatus);
    Route::post('usb/start-prep', StandApiController::class)->defaults('action', Action::StartPrep);
    Route::post('usb/start-eth', StandApiController::class)->defaults('action', Action::StartEth);
    Route::post('usb/stop', StandApiController::class)->defaults('action', Action::StopUsb);
    Route::post('usb/flash-again', StandApiController::class)->defaults('action', Action::FlashAgain);
    Route::post('usb/mark-interrupted', StandApiController::class)->defaults('action', Action::MarkInterrupted);
    Route::post('reprovisions', StandApiController::class)->defaults('action', Action::Prepare);
    Route::get('reprovisions/{operation_id}', StandApiController::class)->defaults('action', Action::Operation);
    Route::post('reprovisions/{operation_id}/confirm', StandApiController::class)->defaults('action', Action::Confirm);
});

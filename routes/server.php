<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use ToolsforProjectZomboid\ModsController;
use ToolsforProjectZomboid\PeopleController;
use ToolsforProjectZomboid\SandboxController;
use ToolsforProjectZomboid\ServerController;
use ToolsforProjectZomboid\WorldController;

// /api/client/servers/{server}/extensions/zomboidtools. The panel lets every person of a server through: each action checks its own rights.
Route::get('/here', [ServerController::class, 'here']);
Route::get('/overview', [ServerController::class, 'overview']);
Route::post('/announce', [ServerController::class, 'announce'])->middleware('throttle:20,1,zomboid-announce');
Route::post('/restart', [ServerController::class, 'restart']);
Route::delete('/restart', [ServerController::class, 'cancel']);
Route::put('/watch', [ServerController::class, 'watch']);

Route::get('/mods', [ModsController::class, 'index']);
Route::post('/mods/look', [ModsController::class, 'look'])->middleware('throttle:30,1,zomboid-look');
Route::put('/mods', [ModsController::class, 'save']);
Route::post('/mods/undo', [ModsController::class, 'undo']);

Route::get('/sandbox', [SandboxController::class, 'index']);
Route::put('/sandbox', [SandboxController::class, 'save']);
Route::post('/sandbox/undo', [SandboxController::class, 'undo']);

Route::get('/people', [PeopleController::class, 'index']);
Route::get('/people/online', [PeopleController::class, 'online']);
Route::post('/people', [PeopleController::class, 'act'])->middleware('throttle:60,1,zomboid-people');

Route::get('/world', [WorldController::class, 'index']);
Route::post('/world/reset', [WorldController::class, 'reset']);
Route::post('/world/move', [WorldController::class, 'again']);
Route::delete('/world/move', [WorldController::class, 'undo']);
Route::post('/world/copies/{copy}', [WorldController::class, 'back'])->where('copy', '[0-9a-f\-]{1,30}');
Route::delete('/world/copies/{copy}', [WorldController::class, 'forget'])->where('copy', '[0-9a-f\-]{1,30}');

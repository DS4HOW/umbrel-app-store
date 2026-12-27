<?php

use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'mfa'])->group(function () {
    // 원래 대시보드는 /dashboard/classic 으로 옮기고 첫 화면을 관계도로 바꾼다.
    Route::get('/dashboard/classic', 'DashboardController@index')->name('dashboard.classic');
    Route::get('/dashboard', 'AnalystController@index')->name('dashboard.index');
    Route::get('/analyst/person/{id}', 'AnalystController@person')->whereNumber('id');
    Route::post('/analyst/person/{id}/photo', 'AnalystController@uploadPhoto')->whereNumber('id')->middleware('throttle:60,1');
    Route::put('/analyst/person/{id}/photo/{photo}', 'AnalystController@choosePhoto')->whereNumber(['id', 'photo'])->middleware('throttle:60,1');
    Route::post('/analyst/command', 'AnalystController@command')->middleware('throttle:30,1');
    Route::post('/analyst/execute', 'AnalystController@execute')->middleware('throttle:30,1');
});

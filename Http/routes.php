<?php

// Alle Routen setzen einen angemeldeten Benutzer voraus; die Controller
// greifen ohne Prüfung auf auth()->user() zu.
Route::group(['middleware' => ['web', 'auth'], 'prefix' => \Helper::getSubdirectory(), 'namespace' => 'Modules\AmeiseModule\Http\Controllers'], function()
{
    Route::get('/ameise/{id}/get-contracts', ['uses' => 'AmeiseController@getContracts'])->name('ameise.get.contracts');
    Route::post('/ameise/ajax', ['uses' => 'AmeiseController@ajax', 'laroute' => true])->name('ameise.ajax');
    Route::get('/ameise/refresh-token', ['uses' => 'AmeiseController@refreshToken'])->name('ameise.refresh');
    Route::post('/ameise/entries/ajax', ['uses' => 'ArchiveEntryController@ajax', 'laroute' => true])->name('ameise.entries.ajax');
    Route::post('/ameise/failures/retry', ['uses' => 'StatusController@retryFailures'])->name('ameise.failures.retry');
    Route::get('/crm/auth', ['uses' => 'AmeiseModuleController@auth', 'laroute' => true])->name('crm.auth');

});

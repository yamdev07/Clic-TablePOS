<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

Route::get('/{any?}', function () {
    $path = public_path('index.html');
    abort_unless(File::exists($path), 404, 'Frontend build manquant dans public/index.html');

    return File::get($path);
})->where('any', '^(?!api|up|sanctum|broadcasting).*$');

<?php

declare(strict_types=1);

use App\Console\Commands\InstallCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

it('registers externa:install', function () {
    expect(Artisan::all())->toHaveKey('externa:install');
});

it('refuses a production dotenv file before making changes', function (): void {
    $path = app()->environmentFilePath();
    app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);
    File::partialMock()->shouldReceive('exists')->with($path)->andReturnTrue();
    File::shouldReceive('get')->with($path)->andReturn("APP_ENV=\"production\" # runtime site\nAPP_KEY=\n");
    File::shouldReceive('put')->never();

    $this->artisan(InstallCommand::class)
        ->expectsOutputToContain('Refusing to write .env')
        ->assertFailed();
});

<?php

namespace DeployGuard\Installer\Actions;

use DeployGuard\Installer\Db;
use DeployGuard\Installer\Environment;
use DeployGuard\Installer\Manifest;

class ScanAction
{
    public function run(): array
    {
        $zips = Manifest::findZips();
        if (empty($zips)) {
            throw new \Exception('No *.dg.zip (or older *.deployguard.zip) packages found in the same directory as this installer\'s folder. Upload the backup package there first.');
        }
        $wp_config_exists = Environment::wpConfigExists();
        $db_from_config   = $wp_config_exists ? Db::readWpConfigDb() : [];
        return [
            'zips'             => $zips,
            'dest_url'         => Environment::detectDestUrl(),
            'wp_config_exists' => $wp_config_exists,
            'wp_core_exists'   => Environment::wpCoreExists(),
            'db_from_config'   => $db_from_config,
        ];
    }
}

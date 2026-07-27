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
            throw new \Exception('No *.deployguard.zip packages found in the same directory as the dg-installer folder. Upload a full backup package first.');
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

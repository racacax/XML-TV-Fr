<?php

require_once 'vendor/autoload.php';

use racacax\XmlTv\Component\Exception\GenerationAbortedException;
use racacax\XmlTv\Component\Generator;
use racacax\XmlTv\Component\Logger;
use racacax\XmlTv\Configurator;

if(!file_exists('config/config.json')) {
    copy('resources/config/default_config.json', 'config/config.json');
}
if(!file_exists('config/channels.json')) {
    copy('resources/config/default_channels.json', 'config/channels.json');
}

Logger::setLogLevel('debug');
Logger::setLogFolder('var/logs/');
$configurator = Configurator::initFromConfigFile(
    'config/config.json'
);
$params = array_slice($argv, 2);
if (in_array('--exit-on-block', $params)) {
    $configurator->setExitOnProviderBlock(true);
}
if (in_array('--no-exit-on-block', $params)) { // Takes precedence over the config and --exit-on-block
    $configurator->setExitOnProviderBlock(false);
}
$generator = $configurator->getGenerator();
date_default_timezone_set('Europe/Paris');
if (in_array('--resume', $params) && !in_array('--skip-generation', $params)) {
    if ($generator->enableResume()) {
        Logger::log("\e[36m[RESUME] \e[39mReprise de la récupération précédente (les chaînes/jours déjà récupérés sont ignorés)\n");
    } else {
        Logger::log("\e[33m[RESUME] \e[39mAucun état de reprise valide (absent ou d'un autre jour). Récupération complète.\n");
    }
}
if(!in_array("--skip-generation", $params)) {
    try {
        $generator->generate();
    } catch (GenerationAbortedException $e) {
        Logger::log("\e[31m[BLOCAGE] \e[39mProvider {$e->getProvider()} bloqué : récupération interrompue, état sauvegardé. Relancez avec --resume (après avoir changé d'IP si besoin). Pas d'export.\n");
        exit(GenerationAbortedException::EXIT_CODE);
    }
}
$generator->exportEpg($configurator->getOutputPath());
if(!in_array('--keep-cache', $params)) {
    $generator->clearCache($configurator->getCachePhysicalTTL());
}

//Logger::clearLog();

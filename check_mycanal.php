<?php
// check_mycanal.php
// Checks whether the current IP can use MyCanal: token retrieval AND the program endpoint
// (the token endpoint can work while the program endpoint answers "Access Denied").
// Exit 0: OK
// Exit 2: blocked or unreachable (launch.sh will retry with a new VPN IP)
//
// The channel used for the check can be changed with the MYCANAL_CHECK_CHANNEL env variable.

require_once __DIR__ . '/vendor/autoload.php';

use racacax\XmlTv\Component\ChannelFactory;
use racacax\XmlTv\Component\Provider\MyCanal;
use racacax\XmlTv\Configurator;

$channelId = getenv('MYCANAL_CHECK_CHANNEL') ?: 'CanalPlusSport4.af';

try {
    date_default_timezone_set('Europe/Paris');
    $provider = new MyCanal(Configurator::getDefaultClient());
    if (!$provider->channelExists($channelId)) {
        throw new \Exception("Unknown MyCanal channel $channelId");
    }

    // Token is region dependent: use the region of the checked channel
    $region = new \ReflectionProperty(MyCanal::class, 'region');
    $region->setValue($provider, $provider->getChannelsList()[$channelId]['region']);
    $token = $provider->getApiKey();
    echo '[MyCanal check] Token OK (' . substr($token, 0, 8) . '...)' . PHP_EOL;

    // Same request (URL + headers) as the real export, bypassing the cache
    $headers = (new \ReflectionProperty(MyCanal::class, 'HEADERS'))->getValue();
    $url = $provider->generateUrl(ChannelFactory::createChannel($channelId), new \DateTimeImmutable('today'));
    $content = (new \ReflectionMethod($provider, 'getContentFromURL'))->invoke($provider, $url, $headers, true);
    if (empty(json_decode($content, true)['timeSlices'])) {
        throw new \Exception('Programs endpoint answered without programs');
    }
    echo '[MyCanal check] Programs endpoint OK' . PHP_EOL;
    exit(0);
} catch (\Throwable $e) {
    echo '[MyCanal check] ' . $e->getMessage() . PHP_EOL;
    exit(2);
}

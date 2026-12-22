<?php

use wedevstudios\quickseo\helpers\PublicHosts;

afterEach(function() {
    PublicHosts::$resolver = null;
});

it('knows which addresses are on the public internet', function(string $address, bool $isPublic) {
    expect(PublicHosts::isPublic($address))->toBe($isPublic);
})->with([
    ['8.8.8.8', true],
    ['2606:4700::1111', true],
    ['127.0.0.1', false],
    ['10.0.0.5', false],
    ['172.16.3.4', false],
    ['192.168.1.1', false],
    ['169.254.169.254', false],
    ['100.64.0.1', false],
    ['0.0.0.0', false],
    ['224.0.0.1', false],
    ['255.255.255.255', false],
    ['::1', false],
    ['::', false],
    ['fe80::1', false],
    ['fd00::1', false],
    ['ff02::1', false],
    // Private addresses in the clothes of public ones.
    ['::ffff:127.0.0.1', false],
    ['::ffff:10.0.0.5', false],
    ['64:ff9b::7f00:1', false],
    ['2002:7f00:1::', false],
]);

it('opens nothing that isn’t a page on the public web', function(string $url) {
    PublicHosts::$resolver = static fn(string $host): array => match ($host) {
        'inside.example' => ['10.1.2.3'],
        'both.example' => ['93.184.215.14', '192.168.0.1'],
        default => ['93.184.215.14'],
    };

    expect(PublicHosts::resolve($url))->toBeNull();
})->with([
    'http://127.0.0.1/',
    'http://[::1]/',
    'http://localhost/',
    'http://2130706433/',
    'http://0x7f000001/',
    'http://0177.0.0.1/',
    'http://127.1/',
    'http://inside.example/',
    'http://both.example/',
    'http://user:secret@good.example/',
    'http://good.example:8080/',
    'ftp://good.example/',
    'file:///etc/hosts',
    'gopher://good.example/',
    'http:///nothing',
]);

it('gives the addresses to connect to', function() {
    PublicHosts::$resolver = static fn(string $host): array => $host === 'nobody.example' ? [] : ['93.184.215.14', '2606:4700::1111'];

    expect(PublicHosts::resolve('https://Good.example/page'))->toBe(['93.184.215.14', '2606:4700::1111'])
        ->and(PublicHosts::resolve('https://nobody.example/'))->toBe([])
        ->and(PublicHosts::resolve('https://8.8.8.8/'))->toBe(['8.8.8.8']);
});

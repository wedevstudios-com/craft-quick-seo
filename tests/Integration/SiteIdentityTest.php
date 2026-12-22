<?php

use wedevstudios\quickseo\models\SiteIdentity;

it('says what is wrong with an identity', function(array $data, array $keys) {
    expect(array_keys(SiteIdentity::problems($data)))->toBe($keys);
})->with([
    'nothing' => [['name' => 'Northwind', 'email' => 'shop@example.test', 'latitude' => '52.5', 'longitude' => '-13.4', 'foundingDate' => '1998', 'profiles' => "https://a.example.test\nhttps://b.example.test"], []],
    'empty' => [['email' => '', 'latitude' => ' ', 'profiles' => '', 'openingHours' => '', 'shipping' => '', 'returns' => ['policy' => '']], []],
    'email' => [['email' => 'shop'], ['email']],
    'place' => [['latitude' => '95', 'longitude' => 'x'], ['latitude', 'longitude']],
    'date' => [['foundingDate' => 'May'], ['foundingDate']],
    'profiles' => [['profiles' => "https://a.example.test\nlinkedin.com/x"], ['profiles']],
    'hours' => [['openingHours' => [['days' => ['Monday'], 'opens' => '09:00', 'closes' => '']]], ['openingHours']],
    'verification' => [['verification' => ['google' => '<script>']], ['verification.google']],
    'shipping' => [['shipping' => [['country' => 'DE', 'rate' => '5', 'currency' => 'Euro']]], ['shipping']],
    'returns' => [['returns' => ['policy' => 'finite', 'countries' => 'DE', 'days' => '']], ['returns']],
    'return fee' => [['returns' => ['policy' => 'finite', 'countries' => 'DE', 'days' => '14', 'fees' => 'fixed']], ['returns']],
]);

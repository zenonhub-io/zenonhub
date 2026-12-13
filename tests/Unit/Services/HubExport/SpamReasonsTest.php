<?php

declare(strict_types=1);

use App\Services\HubExport\SpamReasons;

uses()->group('hub-export');

test('random looking usernames are flagged', function (string $username) {
    expect((new SpamReasons)->hasRandomUsername($username))->toBeTrue();
})->with(['fozKpfkdQPDbualuwyXV', 'QwErTyUiOpAsDfGh', 'kLmNqRsTvWxYzAbC', 'xQzVbNmKjHgFdS']);

test('real looking usernames are not flagged', function (string $username) {
    expect((new SpamReasons)->hasRandomUsername($username))->toBeFalse();
})->with([
    'digitalSloth', 'CryptoKingZenon', 'zenon_fan99', 'JohnSmith', 'mrkennedy', 'SatoshiNakamoto',
    'TheZenonMaximalist', 'strengthandhonour', 'Schwarzenegger', 'NoMPillarOperator', 'ZNNtoTheMoon',
    'alienCoderXYZ', 'Hirschfeld',
]);

test('a username under 10 letters is never random', function () {
    expect((new SpamReasons)->hasRandomUsername('QwErTyUiO'))->toBeFalse();
});

test('an email sharing 4 characters with the username is related', function () {
    $spam = new SpamReasons;

    expect($spam->hasUnrelatedEmail('digitalSloth', 'sloth.dev@example.com'))->toBeFalse()
        ->and($spam->hasUnrelatedEmail('digitalSloth', 'DIGITAL@example.com'))->toBeFalse()
        ->and($spam->hasUnrelatedEmail('digitalSloth', 'jane.doe@example.com'))->toBeTrue();
});

test('the shared substring ignores punctuation', function () {
    expect((new SpamReasons)->hasUnrelatedEmail('zenon_fan99', 'my.zenon-fan@example.com'))->toBeFalse();
});

test('a short username or local part never gets the unrelated email reason', function () {
    $spam = new SpamReasons;

    expect($spam->hasUnrelatedEmail('abc', 'zzzzzz@example.com'))->toBeFalse()
        ->and($spam->hasUnrelatedEmail('digitalSloth', 'a_b@example.com'))->toBeFalse();
});

test('for returns every reason that applies', function () {
    $spam = new SpamReasons;

    expect($spam->for('fozKpfkdQPDbualuwyXV', 'jane@example.com'))->toBe(['random_username', 'unrelated_email'])
        ->and($spam->for('digitalSloth', 'digitalsloth@example.com'))->toBe([]);
});

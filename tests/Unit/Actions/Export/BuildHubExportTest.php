<?php

declare(strict_types=1);

use App\Actions\Export\BuildHubExport;
use App\Models\Nom\Account;
use App\Models\Nom\Pillar;
use App\Models\Nom\Token;
use App\Models\NotificationType;
use App\Models\SocialProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Nom\NetworkSeeder;
use Database\Seeders\TestGenesisSeeder;
use Illuminate\Support\Facades\DB;

uses()->group('hub-export');

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(NetworkSeeder::class);
    $this->seed(TestGenesisSeeder::class);
    User::query()->delete();
});

function readExport(string $path): array
{
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[$zip->getNameIndex($i)] = json_decode($zip->getFromIndex($i), true, flags: JSON_THROW_ON_ERROR);
    }
    $zip->close();

    return $files;
}

function exportFavorite(User $user, $markable, array $attributes = []): void
{
    DB::table('markable_favorites')->insert([
        'user_id' => $user->id,
        'markable_type' => $markable::class,
        'markable_id' => $markable->id,
        'created_at' => '2024-11-19 08:49:09',
        'updated_at' => '2024-11-19 08:49:09',
    ] + $attributes);
}

test('the zip holds the three files with their shapes', function () {
    $user = User::factory()->create([
        'username' => 'digitalSloth',
        'email' => 'sloth@example.com',
        'name' => 'First',
        'email_verified_at' => '2024-11-19 08:49:09',
        'last_login_at' => null,
        'created_at' => '2024-01-02 03:04:05',
    ]);
    DB::table('users')->where('id', $user->id)->update(['surname' => 'Last']);

    $account = Account::factory()->create();
    $token = Token::factory()->create();
    $pillar = Pillar::factory()->create();

    exportFavorite($user, $account, ['label' => 'Mine']);
    exportFavorite($user, $token);

    $type = NotificationType::firstOrCreate(['code' => 'network-az'], ['name' => 'Az', 'category' => 'network']);
    $user->notificationTypes()->attach($type->id, ['data' => []]);

    $verified = Account::factory()->create();
    DB::table('user_nom_verified_accounts_pivot')->insert([
        'user_id' => $user->id,
        'account_id' => $verified->id,
        'nickname' => 'Main',
        'verified_at' => '2024-05-06 07:08:09',
    ]);

    SocialProfile::factory()->for($account, 'profileable')->create(['avatar' => 'https://example.com/a.png']);
    SocialProfile::factory()->for($pillar, 'profileable')->create();
    SocialProfile::factory()->for($token, 'profileable')->create();

    $files = readExport(app(BuildHubExport::class)->build());

    expect(array_keys($files))->toEqualCanonicalizing(['manifest.json', 'users.json', 'social_profiles.json']);

    expect($files['manifest.json'])->toMatchArray([
        'format' => 'zenonhub-export',
        'version' => 1,
        'counts' => ['users' => 1, 'favorites' => 2, 'notifications' => 1, 'verified_addresses' => 1, 'social_profiles' => 3],
    ])->and($files['manifest.json']['exported_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');

    $exported = $files['users.json'][0];
    expect($exported)->toMatchArray([
        'email' => 'sloth@example.com',
        'username' => 'digitalSloth',
        'name' => 'First Last',
        'password' => $user->getRawOriginal('password'),
        'email_verified_at' => '2024-11-19T08:49:09Z',
        'last_login_at' => null,
        'created_at' => '2024-01-02T03:04:05Z',
        'notifications' => ['network-az'],
        'verified_addresses' => [['address' => $verified->address, 'nickname' => 'Main', 'verified_at' => '2024-05-06T07:08:09Z']],
    ])->and($exported['favorites'])->toEqual([
        ['type' => 'account', 'key' => $account->address, 'label' => 'Mine', 'notes' => null, 'created_at' => '2024-11-19T08:49:09Z'],
        ['type' => 'token', 'key' => $token->token_standard, 'label' => null, 'notes' => null, 'created_at' => '2024-11-19T08:49:09Z'],
    ])->and($exported['spam_reasons'])->toBeArray();

    $profiles = collect($files['social_profiles.json'])->keyBy('type');
    expect($profiles->keys()->all())->toEqualCanonicalizing(['account', 'pillar', 'token'])
        ->and($profiles['account']['key'])->toBe($account->address)
        ->and($profiles['account']['avatar_url'])->toBe('https://example.com/a.png')
        ->and($profiles['pillar']['key'])->toBe($pillar->name)
        ->and($profiles['token']['key'])->toBe($token->token_standard)
        ->and(array_keys($profiles['account']))->toBe([
            'type', 'key', 'name', 'bio', 'avatar_url', 'website', 'email', 'x', 'telegram', 'github', 'discord', 'medium', 'updated_at',
        ]);
});

test('the name is null when name and surname are empty', function () {
    User::factory()->create(['name' => null]);

    expect(readExport(app(BuildHubExport::class)->build())['users.json'][0]['name'])->toBeNull();
});

test('a surname alone is the name', function () {
    $user = User::factory()->create(['name' => '']);
    DB::table('users')->where('id', $user->id)->update(['surname' => ' Last ']);

    expect(readExport(app(BuildHubExport::class)->build())['users.json'][0]['name'])->toBe('Last');
});

test('a favourite whose markable no longer exists is left out', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create();
    exportFavorite($user, $account);
    DB::table('markable_favorites')->insert([
        'user_id' => $user->id,
        'markable_type' => Account::class,
        'markable_id' => 999999,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $files = readExport(app(BuildHubExport::class)->build());

    expect($files['users.json'][0]['favorites'])->toHaveCount(1)
        ->and($files['manifest.json']['counts']['favorites'])->toBe(1);
});

test('spam reasons are exported without removing the user', function () {
    User::factory()->create(['username' => 'fozKpfkdQPDbualuwyXV', 'email' => 'jane@example.com']);

    $users = readExport(app(BuildHubExport::class)->build())['users.json'];

    expect($users)->toHaveCount(1)
        ->and($users[0]['spam_reasons'])->toBe(['random_username', 'unrelated_email']);
});

test('profiles with no filled field are left out', function () {
    $empty = ['name' => null, 'bio' => null, 'avatar' => null, 'website' => null, 'email' => null, 'x' => null, 'telegram' => null, 'github' => null, 'discord' => null, 'medium' => null];

    SocialProfile::factory()->for(Account::factory()->create(), 'profileable')->create($empty);
    SocialProfile::factory()->for(Pillar::factory()->create(), 'profileable')->create(['name' => ' ', 'bio' => ''] + $empty);
    $kept = Token::factory()->create();
    SocialProfile::factory()->for($kept, 'profileable')->create(['telegram' => 'https://t.me/zenon'] + $empty);

    $files = readExport(app(BuildHubExport::class)->build());

    expect($files['social_profiles.json'])->toHaveCount(1)
        ->and($files['social_profiles.json'][0]['key'])->toBe($kept->token_standard)
        ->and($files['manifest.json']['counts']['social_profiles'])->toBe(1);
});

test('users are ordered by id and an empty site exports empty lists', function () {
    $files = readExport(app(BuildHubExport::class)->build());

    expect($files['users.json'])->toBe([])
        ->and($files['social_profiles.json'])->toBe([])
        ->and($files['manifest.json']['counts']['users'])->toBe(0);

    $first = User::factory()->create();
    $second = User::factory()->create();

    expect(collect(readExport(app(BuildHubExport::class)->build())['users.json'])->pluck('email')->all())
        ->toBe([$first->email, $second->email]);
});

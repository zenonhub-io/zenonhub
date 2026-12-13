<?php

declare(strict_types=1);

namespace App\Actions\Export;

use App\Models\Favorite;
use App\Models\Nom\Account;
use App\Models\Nom\Pillar;
use App\Models\Nom\Token;
use App\Models\NotificationSubscription;
use App\Models\SocialProfile;
use App\Models\User;
use App\Services\HubExport\SpamReasons;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

/**
 * Writes the members, their favourites, subscriptions, verified
 * addresses and the social profiles into a zip for the new hub.
 */
class BuildHubExport
{
    public const FORMAT = 'zenonhub-export';

    public const VERSION = 1;

    public function __construct(private readonly SpamReasons $spamReasons) {}

    /**
     * Builds the zip in the temp directory and returns its path.
     */
    public function build(): string
    {
        $users = $this->users();
        $profiles = $this->socialProfiles();

        $manifest = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => $this->iso(now()),
            'counts' => [
                'users' => count($users),
                'favorites' => array_sum(array_map(fn (array $user): int => count($user['favorites']), $users)),
                'notifications' => array_sum(array_map(fn (array $user): int => count($user['notifications']), $users)),
                'verified_addresses' => array_sum(array_map(fn (array $user): int => count($user['verified_addresses']), $users)),
                'social_profiles' => count($profiles),
            ],
        ];

        $path = tempnam(sys_get_temp_dir(), 'hub-export');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the export zip.');
        }

        $zip->addFromString('manifest.json', $this->json($manifest));
        $zip->addFromString('users.json', $this->json($users));
        $zip->addFromString('social_profiles.json', $this->json($profiles));
        $zip->close();

        return $path;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function users(): array
    {
        $users = User::query()->orderBy('id')->get();
        $favorites = $this->favoritesByUser();
        $notifications = $this->notificationsByUser();
        $verified = $this->verifiedAddressesByUser();

        return $users->map(fn (User $user): array => [
            'email' => $user->email,
            'username' => $user->username,
            'name' => $this->name($user),
            'password' => $user->getRawOriginal('password'),
            'email_verified_at' => $this->iso($user->email_verified_at),
            'last_login_at' => $this->iso($user->last_login_at),
            'created_at' => $this->iso($user->created_at),
            'spam_reasons' => $this->spamReasons->for((string) $user->username, (string) $user->email),
            'favorites' => $favorites->get($user->id, []),
            'notifications' => $notifications->get($user->id, []),
            'verified_addresses' => $verified->get($user->id, []),
        ])->all();
    }

    /**
     * The old name and surname columns joined with a space.
     */
    private function name(User $user): ?string
    {
        $name = trim(trim((string) $user->name) . ' ' . trim((string) $user->getAttribute('surname')));

        return $name === '' ? null : $name;
    }

    /**
     * @return Collection<int, list<array<string, mixed>>>
     */
    private function favoritesByUser(): Collection
    {
        $favorites = Favorite::query()
            ->whereIn('markable_type', [Account::class, Token::class])
            ->orderBy('id')
            ->get();

        $accounts = Account::query()
            ->whereIn('id', $favorites->where('markable_type', Account::class)->pluck('markable_id'))
            ->pluck('address', 'id');
        $tokens = Token::query()
            ->whereIn('id', $favorites->where('markable_type', Token::class)->pluck('markable_id'))
            ->pluck('token_standard', 'id');

        $rows = [];

        foreach ($favorites as $favorite) {
            $isAccount = $favorite->markable_type === Account::class;
            $key = $isAccount ? $accounts->get($favorite->markable_id) : $tokens->get($favorite->markable_id);

            if ($key === null) {
                continue;
            }

            $rows[$favorite->user_id][] = [
                'type' => $isAccount ? 'account' : 'token',
                'key' => $key,
                'label' => $favorite->label,
                'notes' => $favorite->notes,
                'created_at' => $this->iso($favorite->created_at),
            ];
        }

        return collect($rows);
    }

    /**
     * @return Collection<int, list<string>>
     */
    private function notificationsByUser(): Collection
    {
        return NotificationSubscription::query()
            ->join('notification_types', 'notification_types.id', '=', 'notification_subscriptions.type_id')
            ->orderBy('notification_subscriptions.id')
            ->get(['notification_subscriptions.user_id', 'notification_types.code'])
            ->groupBy('user_id')
            ->map(fn (Collection $rows): array => $rows->pluck('code')->unique()->values()->all());
    }

    /**
     * @return Collection<int, list<array<string, mixed>>>
     */
    private function verifiedAddressesByUser(): Collection
    {
        return DB::table('user_nom_verified_accounts_pivot as pivot')
            ->join('nom_accounts', 'nom_accounts.id', '=', 'pivot.account_id')
            ->orderBy('pivot.user_id')
            ->orderBy('pivot.verified_at')
            ->get(['pivot.user_id', 'nom_accounts.address', 'pivot.nickname', 'pivot.verified_at'])
            ->groupBy('user_id')
            ->map(fn (Collection $rows): array => $rows->map(fn (object $row): array => [
                'address' => $row->address,
                'nickname' => $row->nickname,
                'verified_at' => $this->iso($row->verified_at),
            ])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function socialProfiles(): array
    {
        $types = [
            Account::class => ['account', 'address', Account::query()],
            Pillar::class => ['pillar', 'name', Pillar::query()],
            Token::class => ['token', 'token_standard', Token::query()],
        ];

        $rows = [];

        foreach (SocialProfile::query()->whereIn('profileable_type', array_keys($types))->orderBy('id')->get() as $profile) {
            // Viewing a page created an empty profile, so a profile with no filled field holds nothing to move.
            if (collect(['name', 'bio', 'avatar', 'website', 'email', 'x', 'telegram', 'github', 'discord', 'medium'])
                ->every(fn (string $field): bool => trim((string) $profile->{$field}) === '')) {
                continue;
            }

            [$type, $column, $query] = $types[$profile->profileable_type];
            $key = (clone $query)->whereKey($profile->profileable_id)->value($column);

            if ($key === null) {
                continue;
            }

            $rows[] = [
                'type' => $type,
                'key' => $key,
                'name' => $profile->name,
                'bio' => $profile->bio,
                'avatar_url' => $profile->avatar,
                'website' => $profile->website,
                'email' => $profile->email,
                'x' => $profile->x,
                'telegram' => $profile->telegram,
                'github' => $profile->github,
                'discord' => $profile->discord,
                'medium' => $profile->medium,
                'updated_at' => $this->iso($profile->updated_at),
            ];
        }

        return $rows;
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $date = $value instanceof CarbonInterface ? Carbon::instance($value) : Carbon::parse($value, 'UTC');

        return $date->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

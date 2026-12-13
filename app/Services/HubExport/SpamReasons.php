<?php

declare(strict_types=1);

namespace App\Services\HubExport;

/**
 * Flags usernames and emails that look machine generated. The reasons
 * are advice for the importing admin and never remove a user.
 */
class SpamReasons
{
    public const RANDOM_USERNAME = 'random_username';

    public const UNRELATED_EMAIL = 'unrelated_email';

    private const CONSONANTS = 'bcdfghjklmnpqrstvwxz';

    private const VOWELS = 'aeiou';

    private const SHARED_LENGTH = 4;

    /**
     * @return list<string>
     */
    public function for(string $username, string $email): array
    {
        $reasons = [];

        if ($this->hasRandomUsername($username)) {
            $reasons[] = self::RANDOM_USERNAME;
        }

        if ($this->hasUnrelatedEmail($username, $email)) {
            $reasons[] = self::UNRELATED_EMAIL;
        }

        return $reasons;
    }

    public function hasRandomUsername(string $username): bool
    {
        if (! preg_match('/^[A-Za-z]{10,}$/', $username)) {
            return false;
        }

        if (preg_match_all('/[A-Z]/', substr($username, 1)) < 3) {
            return false;
        }

        $lower = strtolower($username);

        if (preg_match('/[' . self::CONSONANTS . ']{5,}/', $lower)) {
            return true;
        }

        $vowels = preg_match_all('/[' . self::VOWELS . ']/', $lower);

        return $vowels / strlen($lower) < 0.25;
    }

    public function hasUnrelatedEmail(string $username, string $email): bool
    {
        $name = $this->alphanumeric($username);
        $local = $this->alphanumeric(strstr($email, '@', true) ?: $email);

        if (strlen($name) < self::SHARED_LENGTH || strlen($local) < self::SHARED_LENGTH) {
            return false;
        }

        for ($i = 0; $i <= strlen($name) - self::SHARED_LENGTH; $i++) {
            if (str_contains($local, substr($name, $i, self::SHARED_LENGTH))) {
                return false;
            }
        }

        return true;
    }

    private function alphanumeric(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }
}

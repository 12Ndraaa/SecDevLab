<?php

namespace Database\Seeders;

use App\Models\LabSession;
use App\Models\LabUploadedFile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserSeeder extends Seeder
{
    /** Published in the README, so it must never open the owner panel in production. */
    private const PUBLIC_OWNER_PASSWORD = 'owner12345';

    /** Hash of the last OWNER_PASSWORD applied, so an unchanged variable never undoes a change made in the panel. */
    private const APPLIED_OWNER_PASSWORD_KEY = 'secdevlab_applied_owner_password';

    public function run(): void
    {
        $variable = $this->ownerPasswordVariable();
        $isNewVariable = $variable !== null
            && ! Hash::check($variable, (string) Cache::get(self::APPLIED_OWNER_PASSWORD_KEY, ''));

        $this->upsertDemoUser(
            'owner@secdevlab.local',
            'owner@vulnlab.local',
            'Academy Owner',
            $variable ?? $this->fallbackOwnerPassword(),
            User::ROLE_OWNER,
            $isNewVariable
        );

        if ($isNewVariable) {
            Cache::forever(self::APPLIED_OWNER_PASSWORD_KEY, Hash::make($variable));
            $this->command?->info('Owner password set from OWNER_PASSWORD.');
        }

        // The demo learner's password is public, so production does not get this account.
        if (app()->isProduction()) {
            return;
        }

        $this->upsertDemoUser(
            'user@secdevlab.local',
            'user@vulnlab.local',
            'Demo Learner',
            'user12345',
            User::ROLE_USER
        );
    }

    private function ownerPasswordVariable(): ?string
    {
        // A line break pasted into the variable could never be typed in the login form.
        $password = trim((string) config('app.owner_password'), "\r\n");

        return in_array($password, ['', self::PUBLIC_OWNER_PASSWORD], true) ? null : $password;
    }

    private function fallbackOwnerPassword(): string
    {
        if (! app()->isProduction()) {
            return self::PUBLIC_OWNER_PASSWORD;
        }

        $this->command?->warn('OWNER_PASSWORD is missing or public: a new or still public owner password becomes a random one.');

        return Str::password(32);
    }

    private function upsertDemoUser(
        string $email,
        string $legacyEmail,
        string $name,
        string $password,
        string $role,
        bool $replacePassword = false
    ): void {
        DB::transaction(function () use ($email, $legacyEmail, $name, $password, $role, $replacePassword): void {
            $account = User::whereRaw('LOWER(email) = ?', [strtolower($email)])->first();
            $legacy = User::whereRaw('LOWER(email) = ?', [strtolower($legacyEmail)])->first();

            if (! $account && $legacy) {
                $account = $legacy;
                $legacy = null;
            } elseif ($account && $legacy && $legacy->id !== $account->id) {
                $accountSessionsByLab = [];
                foreach (LabSession::where('user_id', $account->id)->get() as $sess) {
                    $accountSessionsByLab[strtolower((string) $sess->lab_id)] = $sess;
                }

                foreach (LabSession::where('user_id', $legacy->id)->get() as $legacySess) {
                    $labKey = strtolower((string) $legacySess->lab_id);
                    if (! isset($accountSessionsByLab[$labKey])) {
                        $legacySess->user_id = $account->id;
                        $legacySess->save();
                        $accountSessionsByLab[$labKey] = $legacySess;
                    } else {
                        $existingSess = $accountSessionsByLab[$labKey];
                        $dirty = false;
                        if ($legacySess->solved && ! $existingSess->solved) {
                            $existingSess->solved = true;
                            $existingSess->solved_at = $legacySess->solved_at;
                            $dirty = true;
                        }
                        if ($legacySess->exfiltrated && ! $existingSess->exfiltrated) {
                            $existingSess->exfiltrated = true;
                            $dirty = true;
                        }
                        if ($dirty) {
                            $existingSess->save();
                        }
                    }
                }

                $existingFileSet = [];
                foreach (LabUploadedFile::where('user_id', $account->id)->get(['lab_id', 'storage_key']) as $f) {
                    $existingFileSet[strtolower($f->lab_id.'|'.$f->storage_key)] = true;
                }

                LabUploadedFile::where('user_id', $legacy->id)->get()->each(static function (LabUploadedFile $file) use ($account, &$existingFileSet): void {
                    $composite = strtolower($file->lab_id.'|'.$file->storage_key);
                    if (! isset($existingFileSet[$composite])) {
                        $file->user_id = $account->id;
                        $file->save();
                        $existingFileSet[$composite] = true;
                    }
                });

                $legacy->delete();
            }

            $account ??= new User();
            $account->email = $email;
            $account->name = $name;
            $isPublic = $account->exists && Hash::check(self::PUBLIC_OWNER_PASSWORD, $account->password);
            $mustReplace = $replacePassword || ($isPublic && $password !== self::PUBLIC_OWNER_PASSWORD);
            if (! $account->exists || ($mustReplace && ! Hash::check($password, $account->password))) {
                $account->password = $password;
                // A new password must also end sessions opened with the old one.
                $account->setRememberToken(Str::random(60));
                if ($account->exists) {
                    DB::table(config('session.table'))->where('user_id', $account->id)->delete();
                }
            }
            $account->role = $role;
            $account->save();
        });
    }
}

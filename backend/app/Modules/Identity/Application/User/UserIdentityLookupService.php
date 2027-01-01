<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final readonly class UserIdentityLookupService implements UserIdentityLookup
{
    public function findActiveAuthor(int $userId): ?array
    {
        $user = DB::table('users')
            ->where('id', $userId)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'username']);

        return $user === null ? null : [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'username' => (string) $user->username,
        ];
    }

    public function findMany(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return [];
        }

        $users = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get([
            'id',
            'name',
            'username',
            'status',
            'deleted_at',
        ]) as $user) {
            $id = (int) $user->id;
            $users[$id] = [
                'id' => $id,
                'name' => (string) $user->name,
                'username' => (string) $user->username,
                'status' => (string) $user->status,
                'deleted_at' => $user->deleted_at === null ? null : (string) $user->deleted_at,
            ];
        }

        return $users;
    }

    public function findName(int $userId): ?string
    {
        $name = DB::table('users')->where('id', $userId)->value('name');

        return $name === null ? null : (string) $name;
    }
}

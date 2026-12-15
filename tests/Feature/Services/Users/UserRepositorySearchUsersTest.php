<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Users;

use App\Models\User;
use App\Services\Users\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(UserRepository::class)]
class UserRepositorySearchUsersTest extends TestCase
{
    use RefreshDatabase;

    public function testFindsHumansByNameUsernameOrEmailOrderedByName(): void
    {
        User::factory()->create(['name' => 'Zed Match', 'username' => 'zed']);
        User::factory()->create(['name' => 'Ada', 'username' => 'match.ada']);
        User::factory()->create(['name' => 'Bea', 'email' => 'match@example.com']);
        User::factory()->create(['name' => 'Unrelated']);

        $names = $this->repository()->searchUsers('match')->pluck('name')->all();

        self::assertSame(['Ada', 'Bea', 'Zed Match'], $names);
    }

    public function testNeverFindsRemovedSystemOrAppAccounts(): void
    {
        User::factory()->create(['name' => 'Match Removed', 'isRemoved' => true]);
        User::factory()->create(['name' => 'Match System', 'employeetype' => 'system']);
        User::factory()->create(['name' => 'Match App', 'employeetype' => 'app']);
        User::factory()->create(['name' => 'Match Human']);

        self::assertSame(['Match Human'], $this->repository()->searchUsers('match')->pluck('name')->all());
    }

    public function testMatchesLikeWildcardsLiterally(): void
    {
        User::factory()->create(['name' => 'Plain']);
        User::factory()->create(['name' => '100% Real']);

        self::assertSame(['100% Real'], $this->repository()->searchUsers('%')->pluck('name')->all());
        self::assertSame([], $this->repository()->searchUsers('_')->pluck('name')->all());
    }

    public function testCapsTheResultAtTheLimit(): void
    {
        User::factory()->count(4)->sequence(
            ['name' => 'Match 1'], ['name' => 'Match 2'], ['name' => 'Match 3'], ['name' => 'Match 4'],
        )->create();

        self::assertCount(2, $this->repository()->searchUsers('match', 2));
        self::assertCount(4, $this->repository()->searchUsers('match'));
    }

    private function repository(): UserRepository
    {
        return $this->app->make(UserRepository::class);
    }
}

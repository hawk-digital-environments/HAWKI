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

    public function testSearchesOnlyTheLocalPartOfEmailsUnlessTheFullAddressIsGiven(): void
    {
        User::factory()->create(['name' => 'Ada', 'username' => 'ada', 'email' => 'ada.lovelace@uni.example']);
        User::factory()->create(['name' => 'Grace', 'username' => 'grace', 'email' => 'grace@uni.example']);

        self::assertSame([], $this->repository()->searchUsers('uni.example')->pluck('name')->all());
        self::assertSame([], $this->repository()->searchUsers('@uni')->pluck('name')->all());
        self::assertSame(['Ada'], $this->repository()->searchUsers('lovelace')->pluck('name')->all());
        self::assertSame(['Grace'], $this->repository()->searchUsers('grace@uni.example')->pluck('name')->all());
    }

    public function testNeverFindsRemovedSystemOrAppAccounts(): void
    {
        User::factory()->create(['name' => 'Match Removed', 'isRemoved' => true]);
        User::factory()->create(['name' => 'Match System', 'employeetype' => 'system']);
        User::factory()->create(['name' => 'Match App', 'employeetype' => 'app']);
        User::factory()->create(['name' => 'Match Human']);

        self::assertSame(['Match Human'], $this->repository()->searchUsers('match')->pluck('name')->all());
    }

    public function testTreatsEverythingButAsciiLettersAndDigitsAsWildcards(): void
    {
        User::factory()->create(['name' => 'Michael M.', 'username' => 'mmuller', 'email' => 'mike.muller@uni.example']);
        User::factory()->create(['name' => 'Mike Müller', 'username' => 'mike2', 'email' => 'm2@uni.example']);
        User::factory()->create(['name' => 'Plain', 'username' => 'plain']);

        self::assertSame(['Michael M.', 'Mike Müller'], $this->repository()->searchUsers('Mike Müller')->pluck('name')->all());
        self::assertSame([], $this->repository()->searchUsers('%%%')->pluck('name')->all());
        self::assertSame([], $this->repository()->searchUsers('ü_ö.ä')->pluck('name')->all());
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

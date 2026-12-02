<?php

namespace Tests\Feature\Portal;

use App\Enums\UserType;
use App\Filament\Portal\Resources\Profiles\Pages\ListProfiles;
use App\Models\Client;
use App\Models\ClientUser;
use App\Models\Profile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Master Code List search (HIA, Dec 2026): "LD Build" returned 580 codes and the 5 LD Build
 * ones sat on page 37. Filament split the search into words - "ld" AND "build" anywhere - so
 * every "Builders" / "Building" matched. Legacy searched the whole phrase and an exact
 * profile number; so does this now.
 */
class MasterCodeListSearchTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create();
        $member = ClientUser::factory()->primary()->create([
            'client_id' => $this->client->id,
            'email' => 'code-search@yopmail.com',
            'status' => true,
            'is_password_change' => true,
        ]);
        $member->refresh();

        $user = User::query()->findOrFail($member->auth_user_id);
        $user->update(['user_type' => UserType::Portal, 'admin_role' => null]);

        $this->actingAs($user);
        Filament::setCurrentPanel('portal');
    }

    private function code(string $name, ?int $id = null): Profile
    {
        return Profile::factory()->create(array_filter([
            'id' => $id,
            'client_id' => $this->client->id,
            'code_profile_name' => $name,
            'deleted' => 0,
            'expired_at' => now()->addYear(),
        ], fn ($v) => $v !== null));
    }

    #[Test]
    public function a_phrase_finds_only_codes_containing_the_whole_phrase(): void
    {
        $wanted = [
            $this->code('LD Build | Incident Report'),
            $this->code('LD Build | Site Induction'),
        ];
        $noise = [
            $this->code('DA Burke Builders | Landing Page'),
            $this->code('LB Building Pty Ltd | Site Induction'),
        ];

        Livewire::test(ListProfiles::class)
            ->searchTable('LD Build')
            ->assertCanSeeTableRecords($wanted)
            ->assertCanNotSeeTableRecords($noise)
            ->assertCountTableRecords(2);
    }

    #[Test]
    public function a_profile_number_matches_exactly(): void
    {
        $exact = $this->code('First', 45);
        $others = [$this->code('Second', 145), $this->code('Third', 4512)];

        Livewire::test(ListProfiles::class)
            ->searchTable('45')
            ->assertCanSeeTableRecords([$exact])
            ->assertCanNotSeeTableRecords($others);
    }
}

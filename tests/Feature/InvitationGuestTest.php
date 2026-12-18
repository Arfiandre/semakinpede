<?php

namespace Tests\Feature;

use App\Models\InvitationGuest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvitationGuestTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_pages_and_mutations_require_the_admin_session(): void
    {
        $guest = InvitationGuest::factory()->create();

        $this->get(route('invitation-guests.index'))->assertRedirect(route('login'));
        $this->get(route('invitation-guests.show', $guest))->assertRedirect(route('login'));
        $this->postJson(route('invitation-guests.store'), ['name' => 'Rani', 'present' => true])->assertUnauthorized();
        $this->patchJson(route('invitation-guests.update', $guest), ['name' => 'Rani', 'present' => true])->assertUnauthorized();
        $this->postJson(route('invitation-guests.check-in', $guest))->assertUnauthorized();
        $this->deleteJson(route('invitation-guests.destroy', $guest->id))->assertUnauthorized();

        $this->assertDatabaseCount('invitation_guests', 1);
        $this->assertDatabaseHas('invitation_guests', ['id' => $guest->id, 'name' => $guest->name, 'checked_in_at' => null]);
    }

    public function test_admin_can_open_the_list_and_the_guest_slug(): void
    {
        $this->actingAs(User::factory()->create());
        $guest = InvitationGuest::factory()->create([
            'name' => 'Ayu Rahma',
            'salutation' => 'Yang Terhormat Dr.',
            'slug' => 'ayu-rahma',
        ]);

        $this->get('/tamu-undangan')->assertInertia(fn (Assert $page) => $page
            ->component('Admin/InvitationGuests')
            ->has('guests', 1)
            ->where('guests.0.name', 'Ayu Rahma')
            ->where('guests.0.salutation', 'Yang Terhormat Dr.')
            ->where('guests.0.checkedInAt', null)
            ->where('guests.0.deleteUrl', route('invitation-guests.destroy', $guest->id))
            ->where('guests.0.url', route('invitation-guests.show', $guest)));

        $this->get('/tamu-undangan/ayu-rahma')->assertInertia(fn (Assert $page) => $page
            ->component('Admin/InvitationGuestCheckIn')
            ->where('guest.name', 'Ayu Rahma')
            ->where('guest.salutation', 'Yang Terhormat Dr.')
            ->where('checkInUrl', route('invitation-guests.check-in', $guest)));
        $this->get('/tamu-undangan/tidak-ditemukan')->assertNotFound();
    }

    public function test_admin_can_add_two_guests_with_the_same_name(): void
    {
        $this->actingAs(User::factory()->create());
        InvitationGuest::factory()->create(['name' => 'Rani Pratama', 'slug' => 'rani-pratama']);

        $this->post(route('invitation-guests.store'), [
            'name' => 'Rani Pratama',
            'salutation' => '  Ibu & Rekan  ',
            'present' => false,
        ])->assertRedirect(route('invitation-guests.index'));

        $guests = InvitationGuest::query()->where('name', 'Rani Pratama')->orderBy('id')->get();
        $this->assertCount(2, $guests);
        $this->assertStringStartsWith('rani-pratama-', $guests[1]->slug);
        $this->assertSame('Ibu & Rekan', $guests[1]->salutation);
        $this->assertNull($guests[0]->salutation);
        $this->assertNull($guests[1]->checked_in_at);
    }

    public function test_admin_can_edit_name_and_reset_attendance_without_breaking_the_check_in_link(): void
    {
        $this->actingAs(User::factory()->create());
        $guest = InvitationGuest::factory()->create([
            'name' => 'Dimas',
            'slug' => 'dimas',
            'checked_in_at' => now(),
        ]);

        $this->patch(route('invitation-guests.update', $guest), [
            'name' => 'Dimas Saputra',
            'salutation' => 'Sdr.',
            'present' => false,
        ])->assertRedirect(route('invitation-guests.index'));

        $this->assertDatabaseHas('invitation_guests', [
            'id' => $guest->id,
            'slug' => 'dimas',
            'name' => 'Dimas Saputra',
            'salutation' => 'Sdr.',
            'checked_in_at' => null,
        ]);
    }

    public function test_admin_can_delete_only_the_selected_guest_and_close_their_check_in_page(): void
    {
        $this->actingAs(User::factory()->create());
        $guest = InvitationGuest::factory()->create([
            'name' => 'Dimas Saputra',
            'slug' => 'dimas-saputra',
            'checked_in_at' => now(),
        ]);
        $otherGuest = InvitationGuest::factory()->create([
            'name' => 'Dimas Saputra',
            'slug' => 'dimas-saputra-lain',
        ]);
        $deleteUrl = route('invitation-guests.destroy', $guest->id);

        $this->delete($deleteUrl)->assertRedirect(route('invitation-guests.index'))
            ->assertSessionHas('success', 'Tamu dihapus.');

        $this->assertModelMissing($guest);
        $this->assertModelExists($otherGuest);
        $this->get(route('invitation-guests.show', $guest))->assertNotFound();
        $this->delete($deleteUrl)->assertNotFound();
    }

    #[TestWith([['salutation' => ' '], null])]
    #[TestWith([[], 'Mbak'])]
    public function test_admin_can_clear_a_salutation_or_leave_it_untouched(array $changes, ?string $expectedSalutation): void
    {
        $this->actingAs(User::factory()->create());
        $guest = InvitationGuest::factory()->create(['name' => 'Ayu Rahma', 'salutation' => 'Mbak']);

        $this->patch(route('invitation-guests.update', $guest), [
            'name' => $guest->name,
            'present' => false,
            ...$changes,
        ])->assertRedirect(route('invitation-guests.index'));

        $this->assertDatabaseHas('invitation_guests', ['id' => $guest->id, 'salutation' => $expectedSalutation]);
    }

    public function test_store_rejects_an_overlong_salutation(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson(route('invitation-guests.store'), [
            'name' => 'Ayu Rahma',
            'salutation' => str_repeat('a', 81),
            'present' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['salutation' => 'Kata sapaan maksimal 80 karakter.']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_check_in_saves_attendance_and_keeps_the_original_time_on_retry(): void
    {
        $this->actingAs(User::factory()->create());
        $guest = InvitationGuest::factory()->create();
        $this->freezeSecond();
        $checkedInAt = now()->toIso8601String();

        $this->postJson(route('invitation-guests.check-in', $guest))
            ->assertOk()
            ->assertJsonPath('checkedInAt', $checkedInAt);
        $this->travel(1)->minute();
        $this->postJson(route('invitation-guests.check-in', $guest))
            ->assertOk()
            ->assertJsonPath('checkedInAt', $checkedInAt);
        $this->get('/tamu-undangan')->assertInertia(fn (Assert $page) => $page
            ->where('guests.0.checkedInAt', $checkedInAt));
    }

    public function test_store_rejects_missing_guest_name_and_invalid_status(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson(route('invitation-guests.store'), ['name' => ' ', 'present' => 'unknown'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'present']);

        $this->assertDatabaseCount('invitation_guests', 0);
    }

    public function test_login_returns_the_requested_guest_page(): void
    {
        $guest = InvitationGuest::factory()->create();
        $admin = User::factory()->create(['username' => 'admin-check-in']);
        $url = route('invitation-guests.show', $guest);

        $this->get($url)->assertRedirect(route('login'));
        $this->postJson(route('admin.login'), ['username' => $admin->username, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('redirect', $url);
    }
}

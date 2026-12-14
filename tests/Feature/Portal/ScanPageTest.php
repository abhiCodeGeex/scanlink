<?php

namespace Tests\Feature\Portal;

use App\Models\ChecklistItem;
use App\Models\ChecklistItemChecked;
use App\Models\Client;
use App\Models\FormBuilderQuestion;
use App\Models\FormBuilderQuestionOption;
use App\Models\Profile;
use App\Models\Weblink;
use Database\Seeders\Phase2Seeder;
use Database\Seeders\Phase3Seeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScanPageTest extends TestCase
{
    use RefreshDatabase;

    protected Client $client;

    protected Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            VerifyCsrfToken::class,
            PreventRequestForgery::class,
        ]);

        $this->seed(Phase2Seeder::class);
        $this->seed(Phase3Seeder::class);

        $this->client = Client::query()->where('url', 'acme-inspections')->firstOrFail();
        $this->profile = Profile::query()
            ->where('client_id', $this->client->id)
            ->where('code_profile_name', 'acme-forklift-a12')
            ->firstOrFail();
    }

    public function test_scan_page_renders_for_valid_profile(): void
    {
        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee($this->profile->name);
    }

    public function test_scan_page_shows_weblink_when_present(): void
    {
        Weblink::query()->create([
            'profile_id' => $this->profile->id,
            'link_button_text' => 'Safety datasheet',
            'link_button_url' => 'https://example.com/sds',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Safety datasheet');
    }

    public function test_scan_page_shows_document_tile_when_present(): void
    {
        $this->profile->documents()->create([
            'client_id' => $this->client->id,
            'name' => 'Inspection PDF',
            'doc_name' => 'storage/documents/sample.pdf',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Inspection PDF');
    }

    public function test_scan_page_shows_checklist_items(): void
    {
        ChecklistItem::query()->create([
            'profile_id' => $this->profile->id,
            'checklist_item' => 'Check tyre pressure',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Checklist')
            ->assertSee('Check tyre pressure');
    }

    public function test_checklist_item_can_be_checked_and_unchecked(): void
    {
        $item = ChecklistItem::query()->create([
            'profile_id' => $this->profile->id,
            'checklist_item' => 'Inspect brakes',
        ]);

        $added = (string) $item->fresh()->getRawOriginal('datetime');

        // One visitor: every request carries the same session cookie, as a phone's browser does.
        $this->withCookie(config('session.cookie'), str_repeat('a', 40));

        $this->post("/{$this->client->url}/{$this->profile->id}/checklist/{$item->id}/check")
            ->assertRedirect("/{$this->client->url}/{$this->profile->id}");

        // The tick is this visitor's (legacy checklist_item_checked); the item keeps its date.
        $this->assertSame(1, ChecklistItemChecked::query()->where('checklist_item_id', $item->id)->count());
        $this->assertSame($added, (string) $item->fresh()->getRawOriginal('datetime'));

        // Ticking twice in one session stays one tick.
        $this->post("/{$this->client->url}/{$this->profile->id}/checklist/{$item->id}/check");
        $this->assertSame(1, ChecklistItemChecked::query()->where('checklist_item_id', $item->id)->count());

        $this->post("/{$this->client->url}/{$this->profile->id}/checklist/{$item->id}/uncheck")
            ->assertRedirect("/{$this->client->url}/{$this->profile->id}");

        $this->assertSame(0, ChecklistItemChecked::query()->where('checklist_item_id', $item->id)->count());
    }

    public function test_a_new_checklist_item_shows_unticked_on_the_scan_page(): void
    {
        ChecklistItem::query()->create([
            'profile_id' => $this->profile->id,
            'checklist_item' => 'Inspect brakes',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Inspect brakes')
            ->assertDontSee('class="done"', false)
            ->assertDontSee('Uncheck');
    }

    public function test_one_visitors_tick_does_not_show_for_another_visitor(): void
    {
        $item = ChecklistItem::query()->create([
            'profile_id' => $this->profile->id,
            'checklist_item' => 'Inspect brakes',
        ]);

        // Another visitor's session ticked it.
        ChecklistItemChecked::query()->create([
            'checklist_item_id' => $item->id,
            'session_id' => 'someone-elses-session',
            'ip' => '203.0.113.9',
            'datetime' => now(),
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Inspect brakes')
            ->assertDontSee('class="done"', false);
    }

    public function test_the_visitors_own_tick_shows_on_the_scan_page(): void
    {
        $item = ChecklistItem::query()->create([
            'profile_id' => $this->profile->id,
            'checklist_item' => 'Inspect brakes',
        ]);

        // This visitor's session, carried on the request by its cookie.
        $sessionId = str_repeat('b', 40);
        $this->withCookie(config('session.cookie'), $sessionId);

        ChecklistItemChecked::query()->create([
            'checklist_item_id' => $item->id,
            'session_id' => $sessionId,
            'ip' => '127.0.0.1',
            'datetime' => now(),
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('class="done"', false)
            ->assertSee('Uncheck');
    }

    public function test_scan_page_renders_radio_options_for_form_questions(): void
    {
        FormBuilderQuestion::query()->create([
            'question_id' => 10,
            'profile_id' => $this->profile->id,
            'form_id' => 1,
            'question_type_id' => 3,
            'question_text' => 'Condition?',
            'question_order' => 1,
        ]);

        FormBuilderQuestionOption::query()->create([
            'question_id' => 10,
            'option_name' => 'Good',
            'question_option_type_id' => 3,
        ]);

        $this->profile->update(['form_active' => true]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Condition?')
            ->assertSee('Good');
    }

    public function test_expired_profile_shows_expired_view(): void
    {
        $this->profile->update(['expired_at' => now()->subDay()]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('Code expired');
    }

    public function test_password_protected_profile_requires_unlock(): void
    {
        $this->profile->update([
            'protect' => true,
            'password' => 'secret-pass',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertSee('password protected');
    }

    public function test_plaintext_profile_password_can_unlock(): void
    {
        $this->withoutMiddleware();

        $this->profile->update([
            'protect' => true,
            'password' => '12345678',
        ]);

        $this->from("/{$this->client->url}/{$this->profile->id}")
            ->post("/{$this->client->url}/{$this->profile->id}/unlock", [
                'password' => '12345678',
            ])
            ->assertRedirect("/{$this->client->url}/{$this->profile->id}");

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertOk()
            ->assertDontSee('password protected');
    }

    public function test_wrong_profile_password_stays_locked(): void
    {
        $this->withoutMiddleware();

        $this->profile->update([
            'protect' => true,
            'password' => '12345678',
        ]);

        $this->from("/{$this->client->url}/{$this->profile->id}")
            ->post("/{$this->client->url}/{$this->profile->id}/unlock", [
                'password' => 'wrong',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('password');
    }

    public function test_visitor_contact_can_be_stored(): void
    {
        $this->withoutMiddleware();

        $this->profile->update([
            'enable_data_collection' => true,
            'data_collection_name' => true,
            'data_collection_email' => true,
        ]);

        $this->from("/{$this->client->url}/{$this->profile->id}")
            ->post("/{$this->client->url}/{$this->profile->id}/visitor", [
                'name' => 'Jane',
                'surname' => 'Visitor',
                'email' => 'jane@example.com',
            ])->assertRedirect();

        $this->assertDatabaseHas('contacts', [
            'id_profile' => $this->profile->id,
            'name' => 'Jane',
            'surname' => 'Visitor',
            'email' => 'jane@example.com',
        ]);
    }

    public function test_form_answers_can_be_submitted(): void
    {
        $this->withoutMiddleware();

        FormBuilderQuestion::query()->create([
            'question_id' => 1,
            'profile_id' => $this->profile->id,
            'form_id' => 1,
            'question_type_id' => 1,
            'question_text' => 'Comments?',
            'question_order' => 1,
        ]);

        $this->from("/{$this->client->url}/{$this->profile->id}")
            ->post("/{$this->client->url}/{$this->profile->id}/form", [
                'answers' => [1 => 'All good'],
            ])->assertRedirect();

        $this->assertDatabaseHas('form_builder_answers', [
            'profile_id' => $this->profile->id,
            'question_id' => 1,
            'question_answer' => 'All good',
        ]);
    }

    public function test_code_profile_with_destination_url_redirects_externally(): void
    {
        $codeType = \App\Models\EquipmentType::query()->where('slag', 'code')->firstOrFail();

        $this->profile->update([
            'type_id' => $codeType->id,
            'url' => 'https://example.com/destination',
        ]);

        $this->get("/{$this->client->url}/{$this->profile->id}")
            ->assertRedirect('https://example.com/destination');
    }

    public function test_marketing_routes_are_available(): void
    {
        $this->get('/pricing')->assertOk();
        $this->get('/faq')->assertOk();
        $this->get('/privacy')->assertOk();
        $this->get('/terms')->assertOk();
    }
}

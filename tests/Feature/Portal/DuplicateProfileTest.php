<?php

namespace Tests\Feature\Portal;

use App\Enums\UserType;
use App\Filament\Portal\Resources\Profiles\Pages\ListProfiles;
use App\Filament\Portal\Resources\Profiles\ProfileResource;
use App\Models\ChecklistItem;
use App\Models\Client;
use App\Models\ClientUser;
use App\Models\CodePurchase;
use App\Models\CollectedContact;
use App\Models\Document;
use App\Models\EquipmentType;
use App\Models\FormBuilderQuestion;
use App\Models\FormBuilderQuestionOption;
use App\Models\FormBuilderRecipient;
use App\Models\Logo;
use App\Models\Participant;
use App\Models\Picture;
use App\Models\Profile;
use App\Models\ProfileContact;
use App\Models\User;
use App\Models\Video;
use App\Models\Weblink;
use App\Services\CodeReleaseService;
use App\Services\ProfileDraftSlotService;
use App\Services\ProfileDuplicator;
use App\Services\ProfileQrService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Master Code List "Duplicate profile": a copy on a new profile number (the next unused code
 * from Code Balance), same template type, everything copied except the Code Profile Name and
 * the Form name, which start blank.
 */
class DuplicateProfileTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private ClientUser $member;

    private EquipmentType $type;

    private Profile $source;

    private Profile $slot;

    private Carbon $slotExpiry;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // QR generation needs files the test env does not have (see the test baseline).
        $this->mock(ProfileQrService::class, fn ($mock) => $mock->shouldReceive('ensureFor')->andReturnNull());

        $this->matchLiveFormQuestionTable();

        $this->client = Client::factory()->create();

        $this->member = ClientUser::factory()->primary()->create([
            'client_id' => $this->client->id,
            'email' => 'duplicate-profile@yopmail.com',
            'status' => true,
            'is_password_change' => true,
        ]);
        $this->member->refresh();

        $this->actAs($this->member);

        $this->type = EquipmentType::query()->firstOrCreate(['slag' => 'product'], ['name' => 'Product']);

        $this->source = Profile::factory()->create([
            'client_id' => $this->client->id,
            'user_id' => $this->member->id,
            'type_id' => $this->type->id,
            'code_profile_name' => 'product 25 aug',
            'name' => 'Pallet jack',
            'description' => 'Rated 2.5 t',
            'address' => '12 Dock Road',
            'notes' => 'Check daily',
            'tiles_order' => '3,1,2,12',
            'protect' => true,
            'password' => 'secret1',
            'show_header' => true,
            'buttonbackcolor' => 'FF0000',
            'shorturl' => 'http://passlink.au/ABCDEFG',
            'analytic_key' => 'analytic-source',
            'form_title' => 'Daily pre-start',
            'form_active' => true,
            'form_is_enable' => false,
            'update_or_not' => true,
            'expired_at' => now()->addMonths(3),
            'code_purchase_id' => 0,
            'free_code' => false,
        ]);

        $this->slotExpiry = now()->addMonths(11)->startOfSecond();
        $this->slot = $this->unusedCode($this->slotExpiry);
    }

    public function test_the_copy_is_written_onto_the_next_unused_code_with_blank_names(): void
    {
        $openBefore = $this->openCodes();

        $copy = $this->duplicator()->duplicate($this->source, $this->member);

        $this->assertNotSame((int) $this->source->id, (int) $copy->id);
        $this->assertSame((int) $this->slot->id, (int) $copy->id, 'the copy takes the next unused code');
        $this->assertSame((int) $this->source->type_id, (int) $copy->type_id);
        $this->assertTrue((bool) $copy->update_or_not, 'the copy is a live profile on the Master Code List');
        $this->assertFalse((bool) $copy->deleted);

        // Stored as the legacy enum strings. On MySQL a raw PHP true went into the
        // enum('0','1') column as index 0 and hid the copy; sqlite cannot reproduce that,
        // so pin the stored values and the Master Code List scope.
        $stored = Profile::query()->findOrFail($copy->id);
        $this->assertSame('1', (string) $stored->getRawOriginal('update_or_not'));
        $this->assertSame('0', (string) $stored->getRawOriginal('deleted'));
        $this->assertTrue(
            Profile::query()->claimedSlot()->whereKey($copy->id)->exists(),
            'the copy is listed on the Master Code List',
        );
        $this->assertFalse(
            Profile::query()->openSlot()->whereKey($copy->id)->exists(),
            'the copy is no longer on Code Balance',
        );

        $this->assertSame('', (string) $copy->code_profile_name);
        $this->assertSame('', (string) $copy->form_title);

        foreach (['name', 'description', 'address', 'notes', 'tiles_order', 'password', 'buttonbackcolor'] as $column) {
            $this->assertSame((string) $this->source->$column, (string) $copy->$column, $column.' is copied');
        }
        $this->assertTrue((bool) $copy->protect);
        $this->assertTrue((bool) $copy->show_header);

        // The code keeps what belongs to the code.
        $this->assertTrue($this->slotExpiry->equalTo($copy->expired_at), 'the slot keeps its own expiry');
        $this->assertSame((int) $this->slot->code_purchase_id, (int) $copy->code_purchase_id);
        $this->assertTrue((bool) $copy->free_code, 'the slot keeps its own free flag');

        // Rebuilt for the new number, never copied.
        $this->assertSame('', (string) $copy->shorturl);
        $this->assertSame('', (string) $copy->analytic_key);

        $this->assertSame($openBefore - 1, $this->openCodes(), 'one code leaves Code Balance');

        // The original is untouched.
        $source = $this->source->fresh();
        $this->assertSame('product 25 aug', $source->code_profile_name);
        $this->assertSame('Daily pre-start', $source->form_title);
        $this->assertSame('http://passlink.au/ABCDEFG', $source->shorturl);
    }

    public function test_a_url_link_copy_has_its_title_blank_too(): void
    {
        $urlType = EquipmentType::query()->firstOrCreate(['slag' => 'code'], ['name' => 'URL Link']);
        $this->source->update(['type_id' => $urlType->id, 'name' => 'Supplier site', 'url' => 'https://example.test']);
        $this->assertSame('Supplier site', $this->source->fresh()->code_profile_name, 'precondition: URL title feeds the name');

        $copy = $this->duplicator()->duplicate($this->source->fresh(), $this->member);

        $this->assertSame('', (string) $copy->name);
        $this->assertSame('', (string) $copy->code_profile_name);
        $this->assertSame('https://example.test', (string) $copy->url);

        // A later save must not refill it.
        $copy->update(['description' => 'touched']);
        $this->assertSame('', (string) $copy->fresh()->code_profile_name);
    }

    public function test_the_profile_rows_are_copied(): void
    {
        Weblink::query()->create([
            'profile_id' => $this->source->id,
            'link_button' => '1',
            'link_button_text' => 'Manual',
            'link_button_url' => 'https://example.test/manual',
        ]);
        ProfileContact::query()->create([
            'profile_id' => $this->source->id,
            'name_company' => 'Depot',
            'telephone' => '0400 000 000',
            'datestamp' => now()->subYear(),
        ]);
        ChecklistItem::query()->create([
            'profile_id' => $this->source->id,
            'checklist_item' => 'Brakes',
            'datetime' => now()->subDay(),
        ]);
        Video::query()->create([
            'client_id' => $this->client->id,
            'profile_id' => $this->source->id,
            'title' => 'Training',
            'video_name' => 'dQw4w9WgXcQ',
            'is_extra' => false,
        ]);

        $copy = $this->duplicator()->duplicate($this->source, $this->member);

        $this->assertDatabaseHas('weblink', ['profile_id' => $copy->id, 'link_button_text' => 'Manual', 'link_button_url' => 'https://example.test/manual']);
        $this->assertDatabaseHas('profile_contact', ['profile_id' => $copy->id, 'name_company' => 'Depot', 'telephone' => '0400 000 000']);
        $this->assertDatabaseHas('video', ['profile_id' => $copy->id, 'title' => 'Training', 'video_name' => 'dQw4w9WgXcQ']);

        $item = ChecklistItem::query()->where('profile_id', $copy->id)->sole();
        $this->assertSame('Brakes', $item->checklist_item);
        // datetime is when the item was added (legacy meaning), so the copy's item is dated today.
        $this->assertSame(now()->toDateString(), $item->datetime?->toDateString());

        // Visitors' ticks stay with the original's items.
        $this->assertSame(0, \App\Models\ChecklistItemChecked::query()->where('checklist_item_id', $item->id)->count());

        // The original keeps its rows.
        $this->assertDatabaseHas('weblink', ['profile_id' => $this->source->id]);
        $this->assertNotNull(ChecklistItem::query()->where('profile_id', $this->source->id)->sole()->datetime);
    }

    public function test_media_rows_are_copied_without_temp_rows_and_only_the_logo_in_use(): void
    {
        Storage::disk('public')->put('profiles/logos/old.png', 'old');
        Storage::disk('public')->put('profiles/logos/current.png', 'current');
        Logo::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'logo_name' => 'profiles/logos/old.png', 'is_temp' => false, 'created_at' => now()->subYear()]);
        Logo::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'logo_name' => 'profiles/logos/current.png', 'is_temp' => false, 'created_at' => now()]);

        Storage::disk('public')->put('profiles/pictures/a.jpg', 'a');
        Storage::disk('public')->put('profiles/pictures/draft.jpg', 'draft');
        Picture::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'picture_name' => 'profiles/pictures/a.jpg', 'txt_footer' => 'Front', 'is_temp' => false]);
        Picture::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'picture_name' => 'profiles/pictures/draft.jpg', 'txt_footer' => '', 'is_temp' => true]);

        Storage::disk('public')->put('profiles/documents/manual.pdf', 'pdf');
        Document::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'name' => 'Manual', 'doc_name' => 'profiles/documents/manual.pdf', 'sort_order' => 4, 'is_temp' => false]);
        Document::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'name' => 'Draft', 'doc_name' => 'profiles/documents/manual.pdf', 'sort_order' => 5, 'is_temp' => true]);

        $copy = $this->duplicator()->duplicate($this->source, $this->member);

        $logos = Logo::query()->where('profile_id', $copy->id)->get();
        $this->assertCount(1, $logos, 'only the logo in use is copied');
        $this->assertSame('current', Storage::disk('public')->get($logos->first()->logo_name));

        $pictures = Picture::query()->where('profile_id', $copy->id)->get();
        $this->assertCount(1, $pictures, 'draft (is_temp) pictures are not copied');
        $this->assertSame('Front', $pictures->first()->txt_footer);

        $documents = Document::query()->where('profile_id', $copy->id)->get();
        $this->assertCount(1, $documents, 'draft (is_temp) documents are not copied');
        $this->assertSame('Manual', $documents->first()->name);
        $this->assertSame(4, (int) $documents->first()->sort_order);
    }

    public function test_files_are_copied_so_deleting_the_original_keeps_the_copys_files(): void
    {
        Storage::disk('public')->put('profiles/logos/bay3.png', 'logo-bytes');
        Storage::disk('public')->put('profiles/pictures/front.jpg', 'picture-bytes');
        Storage::disk('public')->put('profiles/documents/manual.pdf', 'pdf-bytes');
        Logo::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'logo_name' => 'profiles/logos/bay3.png', 'is_temp' => false]);
        Picture::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'picture_name' => 'profiles/pictures/front.jpg', 'txt_footer' => '', 'is_temp' => false]);
        Document::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'name' => 'Manual', 'doc_name' => 'profiles/documents/manual.pdf', 'sort_order' => 0, 'is_temp' => false]);
        // A name that is not on the public disk (the frozen legacy tree): kept as it is.
        Picture::query()->create(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'picture_name' => 'legacy-photo.jpg', 'txt_footer' => '', 'is_temp' => false]);

        $copy = $this->duplicator()->duplicate($this->source, $this->member);

        $logo = Logo::query()->where('profile_id', $copy->id)->sole()->logo_name;
        $pictures = Picture::query()->where('profile_id', $copy->id)->pluck('picture_name');
        $document = Document::query()->where('profile_id', $copy->id)->sole()->doc_name;
        $picture = $pictures->first(fn ($name) => str_starts_with((string) $name, 'profiles/pictures/'));

        $this->assertNotSame('profiles/logos/bay3.png', $logo);
        $this->assertNotSame('profiles/pictures/front.jpg', $picture);
        $this->assertNotSame('profiles/documents/manual.pdf', $document);
        $this->assertContains('legacy-photo.jpg', $pictures->all(), 'a file the app does not own is referenced, not copied');

        $this->assertSame('logo-bytes', Storage::disk('public')->get($logo));
        $this->assertSame('picture-bytes', Storage::disk('public')->get($picture));
        $this->assertSame('pdf-bytes', Storage::disk('public')->get($document));

        app(CodeReleaseService::class)->release($this->source->fresh());

        Storage::disk('public')->assertMissing('profiles/logos/bay3.png');
        Storage::disk('public')->assertExists($logo);
        Storage::disk('public')->assertExists($picture);
        Storage::disk('public')->assertExists($document);
    }

    public function test_the_form_is_copied_under_a_new_form_id(): void
    {
        $this->source->update(['form_id' => 77]);

        $question = $this->formQuestion(1, 'Tyres OK?', ['is_mandatory' => true]);
        FormBuilderQuestionOption::query()->create(['question_id' => $question->question_id, 'option_name' => 'Yes', 'question_option_type_id' => 1]);
        FormBuilderQuestionOption::query()->create(['question_id' => $question->question_id, 'option_name' => 'No', 'question_option_type_id' => 1]);
        $hasMarker = Schema::hasColumn('form_builder_question', 'applied_source');
        // The original's second question came from a library form; its first is its own.
        $this->formQuestion(2, 'Comments', $hasMarker ? ['applied_source' => 'library:5'] : []);
        $this->formQuestion(3, 'Removed question', ['is_deleted' => true]);
        FormBuilderRecipient::query()->create(['form_id' => 77, 'recipient_email' => 'safety-team@yopmail.com']);

        $copy = $this->duplicator()->duplicate($this->source->fresh(), $this->member);

        $formId = (int) $copy->form_id;
        $this->assertGreaterThan(0, $formId);
        $this->assertNotSame(77, $formId);

        $questions = FormBuilderQuestion::query()->where('profile_id', $copy->id)->orderBy('question_order')->get();
        $this->assertSame(['Tyres OK?', 'Comments'], $questions->pluck('question_text')->all(), 'deleted questions are not copied');
        $this->assertTrue($questions->every(fn ($q) => (int) $q->form_id === $formId));
        $this->assertTrue((bool) $questions->first()->is_mandatory);
        $this->assertSame(['Yes', 'No'], FormBuilderQuestionOption::query()->where('question_id', $questions->first()->question_id)->orderBy('question_option_id')->pluck('option_name')->all());

        $this->assertSame(['safety-team@yopmail.com'], FormBuilderRecipient::query()->where('form_id', $formId)->pluck('recipient_email')->all());

        // The copy's form is its own: the editor must not show "Use an existing form ✓ Profile #…".
        // Each question keeps the marker its original had.
        if ($hasMarker) {
            $this->assertSame([null, 'library:5'], $questions->pluck('applied_source')->all());
        }

        $this->assertSame('', (string) $copy->form_title);
        $this->assertSame((bool) $this->source->form_is_enable, (bool) $copy->form_is_enable);
        $this->assertSame((bool) $this->source->form_active, (bool) $copy->form_active);

        // The original form is untouched.
        $this->assertSame(3, FormBuilderQuestion::query()->withoutGlobalScopes()->where('profile_id', $this->source->id)->where('form_id', 77)->count());
        $this->assertSame(['safety-team@yopmail.com'], FormBuilderRecipient::query()->where('form_id', 77)->pluck('recipient_email')->all());
        $this->assertSame(77, (int) $this->source->fresh()->form_id);
    }

    public function test_records_of_use_are_not_copied(): void
    {
        Participant::query()->create(['participant_id' => 1, 'profile_id' => $this->source->id, 'name' => 'Sam', 'is_participated' => true]);
        DB::table('participant_recipient')->insert(['participant_recipient_id' => 1, 'profile_id' => $this->source->id, 'email' => 'organiser@yopmail.com']);
        CollectedContact::query()->create(['id_profile' => $this->source->id, 'name' => 'Visitor', 'surname' => '', 'mobile' => '', 'email' => 'visitor@yopmail.com', 'created_at' => now()]);
        DB::table('form_builder_answers')->insert(['answer_id' => 1, 'question_id' => 1, 'profile_id' => $this->source->id, 'question_answer' => 'Yes']);
        DB::table('orders')->insert(['client_id' => $this->client->id, 'profile_id' => $this->source->id, 'status' => 'New']);
        DB::table('qrimage')->insert(['profile_id' => $this->source->id, 'qrimg_name' => 'qrcode/CSQRIMG'.$this->source->id.'.png']);

        $copy = $this->duplicator()->duplicate($this->source, $this->member);

        $this->assertDatabaseMissing('participant', ['profile_id' => $copy->id]);
        $this->assertDatabaseMissing('participant_recipient', ['profile_id' => $copy->id]);
        $this->assertDatabaseMissing('contacts', ['id_profile' => $copy->id]);
        $this->assertDatabaseMissing('form_builder_answers', ['profile_id' => $copy->id]);
        $this->assertDatabaseMissing('orders', ['profile_id' => $copy->id]);
        $this->assertDatabaseMissing('qrimage', ['profile_id' => $copy->id, 'qrimg_name' => 'qrcode/CSQRIMG'.$this->source->id.'.png']);
    }

    public function test_without_an_unused_code_nothing_is_created(): void
    {
        $this->slot->forceFill(['update_or_not' => true])->save();
        $profiles = Profile::query()->count();

        try {
            $this->duplicator()->duplicate($this->source, $this->member);
            $this->fail('expected the copy to be refused');
        } catch (RuntimeException $exception) {
            $this->assertSame(ProfileDuplicator::NO_UNUSED_CODE, $exception->getMessage());
        }

        $this->assertSame($profiles, Profile::query()->count());
    }

    public function test_an_expired_code_or_a_vocc_card_cannot_be_copied(): void
    {
        $expired = Profile::factory()->create([
            'client_id' => $this->client->id,
            'type_id' => $this->type->id,
            'free_code' => false,
            'expired_at' => now()->subDay(),
        ]);

        try {
            $this->duplicator()->duplicate($expired, $this->member);
            $this->fail('expected an expired profile to be refused');
        } catch (RuntimeException $exception) {
            $this->assertSame(ProfileDuplicator::EXPIRED, $exception->getMessage());
        }

        $voc = Profile::factory()->create([
            'client_id' => $this->client->id,
            'type_id' => EquipmentType::query()->firstOrCreate(['slag' => 'voc'], ['name' => 'VOCC'])->id,
        ]);

        try {
            $this->duplicator()->duplicate($voc, $this->member);
            $this->fail('expected a VOCC profile to be refused');
        } catch (RuntimeException $exception) {
            $this->assertSame(ProfileDuplicator::NOT_DUPLICABLE, $exception->getMessage());
        }

        $this->assertFalse((bool) $this->slot->fresh()->update_or_not, 'the unused code stays on Code Balance');
    }

    public function test_a_sub_user_sees_the_copy_they_made(): void
    {
        $subUser = $this->subUser(addCode: true, allowed: (string) $this->source->id);

        $copy = $this->duplicator()->duplicate($this->source, $subUser);

        $this->assertSame((int) $subUser->id, (int) $copy->user_id);
        $this->assertContains((int) $copy->id, $subUser->fresh()->allowedProfileIds());
    }

    public function test_the_master_code_list_tool_duplicates_and_opens_the_copy(): void
    {
        Livewire::test(ListProfiles::class)
            ->callTableAction('duplicate', $this->source)
            ->assertHasNoTableActionErrors()
            ->assertRedirect(ProfileResource::getUrl('edit', ['record' => $this->slot->id], panel: 'portal'));

        $copy = $this->slot->fresh();
        $this->assertTrue((bool) $copy->update_or_not);
        $this->assertSame('', (string) $copy->code_profile_name);
        $this->assertSame((int) $this->source->type_id, (int) $copy->type_id);
    }

    public function test_the_tool_shows_for_a_primary_user_on_a_normal_profile(): void
    {
        Livewire::test(ListProfiles::class)
            ->assertTableActionVisible('duplicate', $this->source);
    }

    public function test_the_tool_is_hidden_on_a_vocc_profile(): void
    {
        $voc = Profile::factory()->create([
            'client_id' => $this->client->id,
            'type_id' => EquipmentType::query()->firstOrCreate(['slag' => 'voc'], ['name' => 'VOCC'])->id,
            'update_or_not' => true,
        ]);

        Livewire::test(ListProfiles::class)
            ->assertTableActionHidden('duplicate', $voc);
    }

    public function test_the_tool_is_hidden_for_a_sub_user_without_add_code(): void
    {
        $this->actAs($this->subUser(addCode: false, allowed: (string) $this->source->id));

        Livewire::test(ListProfiles::class)
            ->assertTableActionHidden('duplicate', $this->source);
    }

    public function test_the_tool_says_so_when_there_is_no_unused_code(): void
    {
        $this->slot->forceFill(['update_or_not' => true])->save();
        $profiles = Profile::query()->count();

        Livewire::test(ListProfiles::class)
            ->callTableAction('duplicate', $this->source)
            ->assertNotified(ProfileDuplicator::NO_UNUSED_CODE)
            ->assertNoRedirect();

        $this->assertSame($profiles, Profile::query()->count());
    }

    public function test_the_dialog_says_there_are_no_unused_codes_instead_of_offering_duplicate(): void
    {
        $this->slot->forceFill(['update_or_not' => true])->save();

        $action = Livewire::test(ListProfiles::class)
            ->instance()
            ->getTable()
            ->getAction('duplicate')
            ->record($this->source);

        $this->assertSame('No unused codes left', $action->getModalHeading());
        $this->assertStringContainsString('Purchase codes, then duplicate profile '.$this->source->id.'.', (string) $action->getModalDescription());
        $this->assertNull($action->getModalSubmitAction(), 'no Duplicate button without an unused code');
        $this->assertSame('Close', $action->getModalCancelActionLabel());

        // With a code available the dialog offers Duplicate as before.
        $this->slot->forceFill(['update_or_not' => false])->save();
        $this->assertSame('Duplicate this profile?', $action->getModalHeading());
        $this->assertNotNull($action->getModalSubmitAction());
    }

    private function duplicator(): ProfileDuplicator
    {
        return app(ProfileDuplicator::class);
    }

    private function openCodes(): int
    {
        return app(ProfileDraftSlotService::class)->slotCounts((int) $this->client->id)['open'];
    }

    private function unusedCode(Carbon $expiry): Profile
    {
        $purchase = CodePurchase::factory()->create(['client_id' => $this->client->id]);

        return Profile::factory()->create([
            'client_id' => $this->client->id,
            'user_id' => $this->member->id,
            'type_id' => $this->type->id,
            'code_purchase_id' => $purchase->id,
            'code_profile_name' => '',
            'name' => '',
            'description' => '',
            'address' => '',
            'update_or_not' => false,
            'free_code' => true,
            'expired_at' => $expiry,
        ]);
    }

    private function subUser(bool $addCode, string $allowed): ClientUser
    {
        $subUser = ClientUser::factory()->subUser()->create([
            'client_id' => $this->client->id,
            'email' => 'duplicate-sub-'.($addCode ? 'add' : 'noadd').'@yopmail.com',
            'status' => true,
            'is_password_change' => true,
            'access_addcode' => $addCode,
            'access_edit' => true,
            'show_code_profile_id_to_acc_user' => $allowed,
        ]);

        return $subUser->refresh();
    }

    private function actAs(ClientUser $member): void
    {
        $user = User::query()->findOrFail($member->auth_user_id);
        $user->update(['user_type' => UserType::Portal, 'admin_role' => null]);
        $this->actingAs($user);
        Filament::setCurrentPanel('portal');
    }

    /** @param array<string, mixed> $extra */
    private function formQuestion(int $order, string $text, array $extra = []): FormBuilderQuestion
    {
        $id = (int) DB::table('form_builder_question')->max('question_id') + 1;

        DB::table('form_builder_question')->insert(array_merge([
            'question_id' => $id,
            'profile_id' => $this->source->id,
            'form_id' => 77,
            'question_type_id' => 1,
            'question_text' => $text,
            'question_order' => $order,
            'is_deleted' => false,
        ], $extra));

        return FormBuilderQuestion::query()->withoutGlobalScopes()->findOrFail($id);
    }

    /**
     * The test migrations create form_builder_question without several columns the live
     * table has (image_url, is_deleted, default_value, the covid/visitor fields). The form
     * copy writes them, as it does on live, so rebuild the table as live has it.
     */
    private function matchLiveFormQuestionTable(): void
    {
        $missing = array_filter([
            'image_url', 'default_value', 'is_deleted', 'covid_bg_color', 'covid_text_color',
            'visitor_name', 'visitor_phone', 'date', 'time', 'venue_name', 'venue_address',
            'location_description',
        ], fn (string $column): bool => ! Schema::hasColumn('form_builder_question', $column));

        if ($missing === []) {
            return;
        }

        Schema::table('form_builder_question', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                if ($column === 'is_deleted') {
                    $table->boolean('is_deleted')->default(false);
                } else {
                    $table->string($column)->nullable();
                }
            }
        });
    }
}

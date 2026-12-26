<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class AiChatConversationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['ai-chat.enabled' => true, 'ai-chat.gemini.api_key' => null]);
        Http::preventStrayRequests();
    }

    private function student(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    private function conversation(User $student): AiChatConversation
    {
        return $student->aiChatConversations()->create([
            'title' => '相談履歴',
            'context_type' => 'general',
            'title_state' => 'pending',
            'last_message_at' => now(),
        ]);
    }

    private function section(): Section
    {
        $certification = Certification::factory()->published()->create();
        $part = Part::factory()->published()->for($certification)->create();
        $chapter = Chapter::factory()->published()->for($part)->create();

        return Section::factory()->published()->for($chapter)->create();
    }

    public function test_student_can_open_empty_state_and_create_full_screen_conversations(): void
    {
        $student = $this->student();
        $this->actingAs($student)->get(route('ai-chat.index'))->assertOk()
            ->assertSee('まだ相談履歴はありません')->assertSee('API キーが未設定です')
            ->assertDontSee('data-ai-chat-widget', false);
        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertRedirect();
        $first = AiChatConversation::firstOrFail();
        $this->post(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertRedirect();
        $second = AiChatConversation::query()->where('id', '!=', $first->id)->firstOrFail();
        $this->assertDatabaseCount('ai_chat_conversations', 2);
        $this->get(route('ai-chat.index'))->assertRedirect(route('ai-chat.conversations.show', $second));
        $this->get(route('ai-chat.conversations.show', $first))->assertOk()
            ->assertSee('data-message-list', false)->assertSee('新しい相談')
            ->assertDontSee('data-ai-chat-widget', false);
        Http::assertNothingSent();
    }

    public function test_owner_can_rename_read_and_delete_with_cascade(): void
    {
        $student = $this->student();
        $conversation = $this->conversation($student);
        $message = $conversation->messages()->create(['role' => 'user', 'status' => 'completed', 'content' => '質問']);
        $this->actingAs($student)->patch(route('ai-chat.conversations.update', $conversation), ['title' => '手動更新'])
            ->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->assertDatabaseHas('ai_chat_conversations', ['id' => $conversation->id, 'title' => '手動更新', 'title_state' => 'manual']);
        $this->getJson(route('ai-chat.conversations.show', $conversation))->assertOk()
            ->assertJsonPath('messages.0.content', '質問');
        $this->delete(route('ai-chat.conversations.destroy', $conversation))->assertRedirect(route('ai-chat.index'));
        $this->assertDatabaseMissing('ai_chat_conversations', ['id' => $conversation->id]);
        $this->assertDatabaseMissing('ai_chat_messages', ['id' => $message->id]);
    }

    public function test_other_students_cannot_read_rename_delete_or_send(): void
    {
        $conversation = $this->conversation($this->student());
        $this->actingAs($this->student());
        $this->getJson(route('ai-chat.conversations.show', $conversation))->assertForbidden();
        $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => '他人'])->assertForbidden();
        $this->deleteJson(route('ai-chat.conversations.destroy', $conversation))->assertForbidden();
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '他人'])->assertForbidden();
        $this->assertDatabaseHas('ai_chat_conversations', ['id' => $conversation->id, 'title' => '相談履歴']);
        Http::assertNothingSent();
    }

    public function test_all_routes_deny_non_active_students_admin_coach_and_guest(): void
    {
        $conversation = $this->conversation($this->student());
        $this->get(route('ai-chat.index'))->assertRedirect(route('login'));
        foreach ([
            User::factory()->admin()->create(),
            User::factory()->coach()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->invited()->create(),
            User::factory()->student()->withdrawn()->create(),
        ] as $user) {
            $this->actingAs($user);
            $this->getJson(route('ai-chat.index'))->assertForbidden();
            $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertForbidden();
            $this->getJson(route('ai-chat.conversations.show', $conversation))->assertForbidden();
            $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => '変更'])->assertForbidden();
            $this->deleteJson(route('ai-chat.conversations.destroy', $conversation))->assertForbidden();
            $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問'])->assertForbidden();
        }
    }

    public function test_switch_disables_all_routes_and_sidebar_widget(): void
    {
        $student = $this->student();
        $conversation = $this->conversation($student);
        $this->actingAs($student)->get(route('dashboard.index'))->assertOk()
            ->assertSee('data-ai-chat-widget', false)->assertSee(route('ai-chat.index'), false);
        config(['ai-chat.enabled' => false]);
        $this->get(route('dashboard.index'))->assertOk()
            ->assertDontSee('data-ai-chat-widget', false)->assertDontSee(route('ai-chat.index'), false);
        $this->getJson(route('ai-chat.index'))->assertNotFound();
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertNotFound();
        $this->getJson(route('ai-chat.conversations.show', $conversation))->assertNotFound();
        $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => '変更'])->assertNotFound();
        $this->deleteJson(route('ai-chat.conversations.destroy', $conversation))->assertNotFound();
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問'])->assertNotFound();
    }

    public function test_widget_is_hidden_for_coach_admin_and_graduated(): void
    {
        foreach ([User::factory()->coach()->create(), User::factory()->admin()->create(), User::factory()->student()->graduated()->create()] as $user) {
            $this->actingAs($user)->get(route('dashboard.index'))->assertOk()
                ->assertDontSee('data-ai-chat-widget', false)->assertDontSee(route('ai-chat.index'), false);
        }
    }

    public function test_widget_reuses_same_section_but_full_screen_always_creates_new(): void
    {
        $student = $this->student();
        $section = $this->section();
        Enrollment::factory()->for($student, 'user')->for($section->chapter->part->certification)->learning()->create();
        $this->actingAs($student);
        $payload = ['source' => 'widget', 'section_id' => $section->id];
        $id = $this->postJson(route('ai-chat.conversations.store'), $payload)->assertCreated()->json('conversation.id');
        $this->postJson(route('ai-chat.conversations.store'), $payload)->assertOk()->assertJsonPath('conversation.id', $id);
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertCreated();
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen'])->assertCreated();
        $this->assertDatabaseCount('ai_chat_conversations', 3);

        $this->deleteJson(route('ai-chat.conversations.destroy', $id))->assertNoContent();
        $new = $this->postJson(route('ai-chat.conversations.store'), $payload)->assertCreated()->json('conversation.id');
        $this->assertNotSame($id, $new);
    }

    public function test_section_context_requires_current_enrollment_and_all_levels_published(): void
    {
        $student = $this->student();
        $section = $this->section();
        $this->actingAs($student);
        $payload = ['source' => 'widget', 'section_id' => $section->id];
        $this->postJson(route('ai-chat.conversations.store'), $payload)->assertForbidden();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($section->chapter->part->certification)->learning()->create();
        $section->chapter->update(['status' => 'draft']);
        $this->postJson(route('ai-chat.conversations.store'), $payload)->assertForbidden();
        $section->chapter->update(['status' => 'published']);
        $section->chapter->part->certification->update(['status' => 'archived']);
        $this->postJson(route('ai-chat.conversations.store'), $payload)->assertForbidden();
        $section->chapter->part->certification->update(['status' => 'published']);
        $enrollment->update(['status' => 'failed']);
        $this->postJson(route('ai-chat.conversations.store'), $payload)->assertForbidden();
        $this->assertDatabaseCount('ai_chat_conversations', 0);
    }

    public function test_history_remains_but_revoked_section_cannot_send(): void
    {
        $student = $this->student();
        $section = $this->section();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($section->chapter->part->certification)->learning()->create();
        $id = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'section_id' => $section->id])
            ->assertCreated()->json('conversation.id');
        $conversation = AiChatConversation::findOrFail($id);
        $conversation->messages()->create(['role' => 'user', 'status' => 'completed', 'content' => '過去の質問']);
        $enrollment->delete();
        $this->getJson(route('ai-chat.conversations.show', $id))->assertOk()->assertJsonPath('messages.0.content', '過去の質問');
        $this->get(route('ai-chat.conversations.show', $id))->assertOk()->assertSee('追加質問はできません');
        $this->postJson(route('ai-chat.conversations.messages.store', $id), ['content' => '新しい質問'])->assertForbidden();
        $this->assertDatabaseCount('ai_chat_messages', 1);
        $this->assertDatabaseCount('ai_chat_daily_usages', 0);
        Http::assertNothingSent();
    }

    public function test_input_validation(): void
    {
        $student = $this->student();
        $conversation = $this->conversation($student);
        $this->actingAs($student);
        foreach (['', str_repeat('あ', 101)] as $title) {
            $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => $title])->assertUnprocessable()->assertJsonValidationErrors('title');
        }
        foreach (['', str_repeat('あ', 2001)] as $content) {
            $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => $content])->assertUnprocessable()->assertJsonValidationErrors('content');
        }
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => str_repeat('あ', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->postJson(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'section_id' => $this->section()->id])
            ->assertUnprocessable()->assertJsonValidationErrors('section_id');
        Http::assertNothingSent();
    }
}

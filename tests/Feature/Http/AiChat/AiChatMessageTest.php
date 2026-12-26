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
use App\Services\GeminiService;
use Database\Seeders\AiChatDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class AiChatMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'ai-chat.enabled' => true,
            'ai-chat.daily_limit' => 50,
            'ai-chat.history_limit' => 20,
            'ai-chat.auto_title' => false,
            'ai-chat.gemini.api_key' => 'fake-test-key',
            'ai-chat.gemini.model' => 'gemini-2.5-flash-lite',
        ]);
        Http::preventStrayRequests();
    }

    private function geminiResponseFixture(string $text): array
    {
        return [
            'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 27, 'candidatesTokenCount' => 16],
        ];
    }

    private function fakeSuccess(string $text = '概念を整理しましょう。'): void
    {
        Http::fake([GeminiService::BASE_URL.'*' => Http::response($this->geminiResponseFixture($text))]);
    }

    private function student(array $attributes = []): User
    {
        return User::factory()->student()->inProgress()->create($attributes);
    }

    private function start(User $student, array $data = []): AiChatConversation
    {
        $id = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), $data + ['source' => 'full-screen'])
            ->assertCreated()->json('conversation.id');

        return AiChatConversation::findOrFail($id);
    }

    public function test_success_persists_both_messages_and_internal_metadata_only(): void
    {
        $this->fakeSuccess();
        $student = $this->student();
        $conversation = $this->start($student);
        $response = $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問です'])
            ->assertOk()->assertJsonPath('user_message.content', '質問です')
            ->assertJsonPath('assistant_message.status', 'completed')
            ->assertJsonPath('assistant_message.content', '概念を整理しましょう。')
            ->assertJsonMissingPath('assistant_message.model')
            ->assertJsonMissingPath('assistant_message.output_tokens')
            ->assertJsonMissingPath('assistant_message.response_time_ms');
        $this->assertDatabaseHas('ai_chat_messages', [
            'id' => $response->json('assistant_message.id'),
            'model' => 'gemini-2.5-flash-lite', 'input_tokens' => 27, 'output_tokens' => 16, 'status' => 'completed',
        ]);
        $this->assertNotNull($conversation->messages()->where('role', 'assistant')->firstOrFail()->response_time_ms);
        $this->getJson(route('ai-chat.conversations.show', $conversation))->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonMissingPath('messages.1.model')->assertJsonMissingPath('messages.1.input_tokens');
        $this->get(route('ai-chat.conversations.show', $conversation))->assertOk()
            ->assertSee('概念を整理しましょう。')->assertDontSee('gemini-2.5-flash-lite')->assertDontSee('16 tokens');
        Http::assertSent(fn (Request $r) => $r->url() === GeminiService::BASE_URL.'gemini-2.5-flash-lite:generateContent'
            && $r->hasHeader('x-goog-api-key', 'fake-test-key') && $r['contents'][0]['parts'][0]['text'] === '質問です');
        Http::assertSentCount(1);
    }

    public function test_title_generated_once_after_first_success_and_manual_title_preserved(): void
    {
        config(['ai-chat.auto_title' => true]);
        Http::fake([GeminiService::BASE_URL.'*' => Http::sequence()
            ->push($this->geminiResponseFixture('回答1'))->push($this->geminiResponseFixture('学習のコツ'))->push($this->geminiResponseFixture('回答2'))]);
        $conversation = $this->start($this->student());
        $url = route('ai-chat.conversations.messages.store', $conversation);
        $this->postJson($url, ['content' => '質問1'])->assertOk()->assertJsonPath('conversation.title', '学習のコツ');
        $this->assertSame('generated', $conversation->fresh()->title_state);
        $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => '手動タイトル'])->assertOk();
        $this->postJson($url, ['content' => '質問2'])->assertOk()->assertJsonPath('conversation.title', '手動タイトル');
        Http::assertSentCount(3);
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $conversation->user_id, 'sent_count' => 2]);
    }

    public function test_title_generation_failure_preserves_title_and_does_not_repeat(): void
    {
        config(['ai-chat.auto_title' => true]);
        Http::fake([GeminiService::BASE_URL.'*' => Http::sequence()
            ->push($this->geminiResponseFixture('回答1'))->pushStatus(503)->push($this->geminiResponseFixture('回答2'))]);
        $conversation = $this->start($this->student());
        $url = route('ai-chat.conversations.messages.store', $conversation);
        $this->postJson($url, ['content' => '質問'])->assertOk()->assertJsonPath('conversation.title', '新しい相談');
        $this->postJson($url, ['content' => '再質問'])->assertOk()->assertJsonPath('conversation.title', '新しい相談');
        Http::assertSentCount(3);
    }

    public function test_manual_title_before_first_message_is_never_overwritten(): void
    {
        config(['ai-chat.auto_title' => true]);
        $this->fakeSuccess();
        $conversation = $this->start($this->student());
        $title = str_repeat('題', 100);
        $this->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => $title])->assertOk();
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => str_repeat('あ', 2000)])
            ->assertOk()->assertJsonPath('conversation.title', $title);
        Http::assertSentCount(1);
    }

    public function test_title_disabled_and_initial_question_from_full_screen(): void
    {
        $this->fakeSuccess();
        $student = $this->student();
        $response = $this->actingAs($student)->post(route('ai-chat.conversations.store'), [
            'source' => 'full-screen', 'message' => '最初の質問',
        ]);
        $conversation = $student->aiChatConversations()->firstOrFail();
        $response->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->assertSame('新しい相談', $conversation->title);
        $this->assertDatabaseCount('ai_chat_messages', 2);
        Http::assertSentCount(1);
    }

    public function test_api_failure_keeps_question_and_error_and_resend_is_new_send(): void
    {
        config(['ai-chat.auto_title' => true]);
        Http::fake([GeminiService::BASE_URL.'*' => Http::sequence()
            ->push(['error' => ['message' => 'private upstream response']], 503)
            ->push($this->geminiResponseFixture('成功'))->push($this->geminiResponseFixture('再質問の相談'))]);
        $conversation = $this->start($this->student());
        $url = route('ai-chat.conversations.messages.store', $conversation);
        $this->postJson($url, ['content' => '再送したい質問'])->assertOk()->assertJsonPath('assistant_message.status', 'error')
            ->assertDontSee('private upstream response')->assertJsonMissingPath('assistant_message.error_detail');
        $this->assertSame('pending', $conversation->fresh()->title_state);
        $this->assertDatabaseHas('ai_chat_messages', ['conversation_id' => $conversation->id, 'role' => 'assistant', 'status' => 'error', 'error_detail' => 'http_503']);
        $this->postJson($url, ['content' => '再送したい質問'])->assertOk()
            ->assertJsonPath('assistant_message.status', 'completed')->assertJsonPath('conversation.title', '再質問の相談');
        $this->assertDatabaseCount('ai_chat_messages', 4);
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $conversation->user_id, 'sent_count' => 2]);
        Http::assertSentCount(3);
    }

    public function test_empty_response_is_error_and_missing_key_does_not_call_external_service(): void
    {
        Http::fake([GeminiService::BASE_URL.'*' => Http::response(['candidates' => []])]);
        $conversation = $this->start($this->student());
        $url = route('ai-chat.conversations.messages.store', $conversation);
        $this->postJson($url, ['content' => '空の応答'])->assertOk()->assertJsonPath('assistant_message.status', 'error');
        config(['ai-chat.gemini.api_key' => null]);
        $this->postJson($url, ['content' => '未設定'])->assertOk()
            ->assertJsonPath('assistant_message.status', 'error')
            ->assertJsonPath('assistant_message.content', 'AI 相談は現在利用できません（API キーが未設定です）。');
        $this->assertDatabaseCount('ai_chat_messages', 4);
        Http::assertSentCount(1);
    }

    public function test_daily_limit_by_student_is_not_refunded_on_delete_and_resets_at_jst_midnight(): void
    {
        config(['ai-chat.daily_limit' => 1]);
        $this->travelTo(now('Asia/Tokyo')->setDate(2026, 12, 26)->setTime(23, 59, 59));
        Http::fake([GeminiService::BASE_URL.'*' => Http::response([], 429)]);
        $student = $this->student();
        $conversation = $this->start($student);
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '失敗もカウント'])->assertOk()
            ->assertJsonPath('assistant_message.status', 'error');
        $this->deleteJson(route('ai-chat.conversations.destroy', $conversation))->assertNoContent();
        $new = $this->start($student);
        $this->postJson(route('ai-chat.conversations.messages.store', $new), ['content' => '上限'])->assertStatus(429);
        $other = $this->start($this->student());
        $this->postJson(route('ai-chat.conversations.messages.store', $other), ['content' => '別のユーザー'])->assertOk();
        $this->travelTo(now('Asia/Tokyo')->addSecond());
        $this->actingAs($student)->postJson(route('ai-chat.conversations.messages.store', $new), ['content' => '日付変更後'])->assertOk();
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $student->id, 'usage_date' => '2026-12-26', 'sent_count' => 1]);
        $this->assertDatabaseHas('ai_chat_daily_usages', ['user_id' => $student->id, 'usage_date' => '2026-12-27', 'sent_count' => 1]);
        Http::assertSentCount(3);
        $this->travelBack();
    }

    public function test_history_includes_only_latest_twenty_completed_messages(): void
    {
        $this->fakeSuccess();
        $conversation = $this->start($this->student());
        for ($i = 1; $i <= 22; $i++) {
            $conversation->messages()->create([
                'content' => 'history-'.$i, 'role' => $i % 2 ? 'user' : 'assistant', 'status' => 'completed',
            ])->forceFill(['created_at' => now()->subMinutes(30 - $i)])->save();
        }
        $conversation->messages()->create(['content' => 'excluded-error', 'role' => 'assistant', 'status' => 'error']);
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => 'latest-question'])->assertOk();

        $request = Http::recorded()->first()[0];
        $texts = collect($request['contents'])->flatMap(fn ($c) => array_column($c['parts'], 'text'))
            ->reject(fn ($text) => $text === '以下は直近の会話履歴です。')->values()->all();
        $expected = array_map(fn ($i) => 'history-'.$i, range(4, 22));
        $expected[] = 'latest-question';
        $this->assertSame($expected, $texts);
    }

    public function test_section_context_is_only_authorized_titles_and_numbers_not_body_or_pii(): void
    {
        $this->fakeSuccess();
        $student = $this->student(['name' => 'PRIVATE_NAME', 'email' => 'private-student@example.test']);
        $certification = Certification::factory()->published()->create(['name' => '対象資格']);
        $part = Part::factory()->published()->for($certification)->create(['order' => 1, 'title' => '基礎']);
        $chapter = Chapter::factory()->published()->for($part)->create(['order' => 2, 'title' => 'アルゴリズム']);
        $section = Section::factory()->published()->for($chapter)->create(['order' => 3, 'title' => '探索', 'body' => 'PRIVATE_MATERIAL_BODY']);
        Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $conversation = $this->start($student, ['source' => 'widget', 'section_id' => $section->id]);
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '教えて'])->assertOk();

        $request = Http::recorded()->first()[0];
        $data = json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $prompt = $request['systemInstruction']['parts'][0]['text'];
        foreach (['対象資格', '"Part":{"番号":1,"タイトル":"基礎"}', '"Chapter":{"番号":2,"タイトル":"アルゴリズム"}', '"Section":{"番号":3,"タイトル":"探索"}'] as $expected) {
            $this->assertStringContainsString($expected, $prompt);
        }
        foreach (['PRIVATE_MATERIAL_BODY', 'PRIVATE_NAME', 'private-student@example.test', $student->id, $section->id] as $secret) {
            $this->assertStringNotContainsString($secret, $data);
        }
    }

    public function test_general_context_uses_only_default_qualification_or_none(): void
    {
        $this->fakeSuccess();
        $student = $this->student();
        $certification = Certification::factory()->published()->create(['name' => 'DEFAULT_CERT']);
        $other = Certification::factory()->published()->create(['name' => 'OTHER_CERT']);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        Enrollment::factory()->for($student, 'user')->for($other)->learning()->create();
        $student->update(['default_enrollment_id' => $enrollment->id]);
        $conversation = $this->start($student);
        $this->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '教えて'])->assertOk();
        $student->update(['default_enrollment_id' => null]);
        $new = $this->start($student);
        $this->postJson(route('ai-chat.conversations.messages.store', $new), ['content' => '教えて'])->assertOk();
        $requests = Http::recorded();
        $first = $requests[0][0]['systemInstruction']['parts'][0]['text'];
        $second = $requests[1][0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('DEFAULT_CERT', $first);
        $this->assertStringNotContainsString('OTHER_CERT', $first);
        $this->assertStringNotContainsString('DEFAULT_CERT', $second);
        $this->assertStringNotContainsString('OTHER_CERT', $second);
    }

    public function test_demo_seeder_is_local_no_external_calls_and_keeps_fixture_history(): void
    {
        $student = $this->student(['email' => 'student@certify-lms.test']);
        $certification = Certification::factory()->published()->create();
        $part = Part::factory()->published()->for($certification)->create();
        $chapter = Chapter::factory()->published()->for($part)->create();
        Section::factory()->published()->for($chapter)->create();
        Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $this->seed(AiChatDemoSeeder::class);
        $this->seed(AiChatDemoSeeder::class);
        $this->assertSame(3, $student->aiChatConversations()->count());
        $this->assertDatabaseHas('ai_chat_messages', ['role' => 'assistant', 'status' => 'error']);
        $this->assertDatabaseHas('ai_chat_conversations', ['user_id' => $student->id, 'context_type' => 'section']);
        $this->assertSame(0, DB::table('ai_chat_daily_usages')->count());
        Http::assertNothingSent();
    }
}

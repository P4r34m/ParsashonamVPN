<?php

namespace Tests\Feature;

use App\Filament\Resources\Tutorials\Pages\ManageTutorials;
use App\Models\Tutorial;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TutorialTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'https://localhost/api/admin/v1/tutorials';

    private const PUBLIC = '/api/v1/tutorials';

    private function admin(): User
    {
        $user = User::factory()->create(['email' => 'admin@example.com', 'password' => 'testing-123']);
        $this->withBasicAuth($user->email, 'testing-123');

        return $user;
    }

    private function video(): UploadedFile
    {
        // ISO base media file header, recognized by libmagic as video/mp4.
        $bytes = pack('N', 28).'ftypisom'.pack('N', 512).'isomiso2avc1'.str_repeat("\0", 1200);

        return UploadedFile::fake()->createWithContent('clip.mp4', $bytes)->mimeType('video/mp4');
    }

    public function test_both_clients_see_same_published_titles_in_admin_order(): void
    {
        $this->getJson(self::ADMIN)->assertUnauthorized();
        $this->postJson(self::ADMIN, [])->assertUnauthorized();
        $this->admin();
        $first = $this->postJson(self::ADMIN, ['title' => 'First entry', 'video_url' => 'https://cdn.test/one.mp4', 'sort_order' => 3])
            ->assertCreated()->assertJsonPath('data.is_published', true)->json('data.id');
        $hidden = $this->postJson(self::ADMIN, ['title' => 'Draft', 'video_url' => 'https://cdn.test/two.mp4', 'is_published' => false])
            ->assertCreated()->json('data.id');
        $last = $this->postJson(self::ADMIN, ['title' => 'Before first', 'video_url' => 'https://cdn.test/three.mp4', 'sort_order' => 1])
            ->assertCreated()->json('data.id');
        $this->getJson(self::PUBLIC)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $last)->assertJsonMissingPath('data.0.is_published');
        $this->getJson(self::PUBLIC.'/'.$hidden)->assertNotFound();
        $this->getJson(self::ADMIN.'?q=Draft')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hidden);
        $this->patchJson(self::ADMIN.'/'.$first, ['title' => 'Updated', 'sort_order' => 0])->assertOk();
        $this->getJson(self::PUBLIC)->assertJsonPath('data.0.title', 'Updated');
        $this->deleteJson(self::ADMIN.'/'.$last)->assertNoContent();
        $this->getJson(self::PUBLIC.'/'.$last)->assertNotFound();

        $this->postJson(self::ADMIN, ['title' => 'No source'])->assertUnprocessable();
        $this->postJson(self::ADMIN, ['title' => 'Bad', 'video_url' => 'http://example.test/x.mp4'])->assertUnprocessable();
        $this->postJson(self::ADMIN, ['title' => 'Bad', 'video_url' => 'https://user:pass@example.test/x.mp4'])->assertUnprocessable();
        $this->getJson('https://localhost/api/admin/v1/schema')->assertJsonPath('resources.tutorials.fields.0.key', 'title');
    }

    public function test_pagination_keeps_drafts_out_of_public_page_counts(): void
    {
        $this->admin();
        foreach (range(1, 13) as $i) {
            $this->postJson(self::ADMIN, [
                'title' => 'Lesson '.$i, 'video_url' => 'https://cdn.test/lesson.mp4',
                'is_published' => $i > 2, 'sort_order' => 14 - $i,
            ])->assertCreated();
        }
        $this->getJson(self::PUBLIC.'?page=2')->assertOk()->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Lesson 3');
        $this->getJson(self::ADMIN.'?page=2&sort_by=id&direction=asc')->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('data.0.title', 'Lesson 11');
    }

    public function test_uploaded_video_supports_ranges_and_is_revoked_on_unpublish_replace_or_delete(): void
    {
        $disk = Storage::fake('local');
        $this->admin();
        config(['app.url' => 'https://localhost']);
        $invalid = UploadedFile::fake()->createWithContent('not-video.mp4', '<html>text</html>');
        $this->post(self::ADMIN, ['title' => 'Wrong file', 'video' => $invalid])->assertUnprocessable();
        $result = $this->post(self::ADMIN, ['title' => 'Video', 'video' => $this->video()])->assertCreated();
        $id = $result->json('data.id');
        $url = $result->json('data.video_url');
        $this->get($url, ['Range' => 'bytes=0-15'])->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Length', '16')->assertHeader('Accept-Ranges', 'bytes');
        $this->patchJson(self::ADMIN.'/'.$id, ['video_url' => $url])->assertOk();
        $this->patchJson(self::ADMIN.'/'.$id, ['is_published' => false])->assertOk();
        $this->get($url)->assertNotFound();
        $newUrl = $this->post(self::ADMIN.'/'.$id, ['video' => $this->video(), 'is_published' => '1'])->assertOk()->json('data.video_url');
        $this->assertNotSame($url, $newUrl);
        $this->get($url)->assertNotFound();
        $this->get($newUrl)->assertOk();
        $this->assertCount(1, $disk->files('tutorials'));
        $this->deleteJson(self::ADMIN.'/'.$id)->assertNoContent();
        $this->get($newUrl)->assertNotFound();
        $this->assertEmpty($disk->files('tutorials'));
    }

    public function test_filament_and_admin_api_edit_the_same_tutorial(): void
    {
        Storage::fake('local');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $user = $this->admin();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get('/admin/tutorials')->assertOk()->assertSee('آموزش‌ها');
        Livewire::test(ManageTutorials::class)
            ->callAction('create', ['title' => 'From web', 'source' => 'file', 'video' => $this->video(), 'sort_order' => 2, 'is_published' => true])
            ->assertHasNoActionErrors();
        $lesson = Tutorial::sole();
        $this->getJson(self::ADMIN.'/'.$lesson->id)->assertOk()->assertJsonPath('data.title', 'From web');
        $this->patchJson(self::ADMIN.'/'.$lesson->id, ['title' => 'From bot'])->assertOk();
        Livewire::test(ManageTutorials::class)
            ->assertCanSeeTableRecords([$lesson])
            ->callAction(TestAction::make('edit')->table($lesson), ['title' => 'Renamed'])
            ->assertHasNoActionErrors();
        $this->getJson(self::PUBLIC.'/'.$lesson->id)->assertJsonPath('data.title', 'Renamed')->assertJsonPath('data.video_url', $lesson->videoUrl());
        Livewire::test(ManageTutorials::class)
            ->callAction(TestAction::make('edit')->table($lesson), ['source' => 'url', 'video_url' => 'https://cdn.test/movie.mp4'])
            ->assertHasNoActionErrors();
        $this->getJson(self::PUBLIC.'/'.$lesson->id)->assertJsonPath('data.video_url', 'https://cdn.test/movie.mp4');
        $this->get($lesson->videoUrl())->assertNotFound();
    }
}

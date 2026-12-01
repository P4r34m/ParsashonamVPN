<?php

namespace Tests\Feature;

use App\Filament\Resources\TutorialCategories\Pages\ManageTutorialCategories;
use App\Filament\Resources\Tutorials\Pages\ManageTutorials;
use App\Models\Tutorial;
use App\Models\TutorialCategory;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TutorialCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'https://localhost/api/admin/v1';

    private const CATEGORIES = self::ADMIN.'/tutorial-categories';

    private const BROWSE = '/api/v1/tutorials/browse';

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'catalogue@example.test', 'password' => 'password123']);
        $this->withBasicAuth($admin->email, 'password123');

        return $admin;
    }

    private function category(string $title, ?int $parent = null): int
    {
        return $this->postJson(self::CATEGORIES, ['title' => $title, 'parent_id' => $parent])
            ->assertCreated()->assertJsonPath('data.parent_id', $parent)->json('data.id');
    }

    public function test_browsing_any_depth_with_old_uncategorized_videos_and_flat_clients(): void
    {
        $this->admin();
        $main = $this->category('ابتدا');
        $sub = $this->category('اندروید', $main);
        $nested = $this->category('اتصال', $sub);
        $this->postJson(self::ADMIN.'/tutorials', ['title' => 'Root lesson', 'video_url' => 'https://cdn.test/root.mp4'])->assertCreated();
        $video = ['title' => 'Nested lesson', 'video_url' => 'https://cdn.test/nested.mp4'];
        $id = $this->postJson(self::ADMIN.'/tutorials', $video + ['category_id' => $nested])->assertCreated()->json('data.id');
        $this->postJson(self::ADMIN.'/tutorials', ['title' => 'Draft', 'is_published' => false, 'category_id' => $nested, 'video_url' => 'https://cdn.test/draft.mp4'])->assertCreated();
        $this->getJson(self::BROWSE)->assertOk()->assertJsonPath('category', null)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'category')->assertJsonPath('data.0.id', $main)
            ->assertJsonPath('data.1.type', 'tutorial')->assertJsonPath('data.1.title', 'Root lesson');
        $this->getJson(self::BROWSE.'?category_id='.$sub)->assertJsonPath('category.parent_id', $main)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $nested);
        $this->getJson(self::BROWSE.'?category_id='.$nested)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'tutorial')->assertJsonPath('data.0.video_url', $video['video_url']);
        $this->getJson('/api/v1/tutorials')->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.type');
        $this->getJson('/api/v1/tutorials/'.$id)->assertExactJson(['data' => ['id' => $id] + $video]);
        $this->getJson(self::BROWSE.'?category_id=999999')->assertNotFound();
        $this->getJson(self::BROWSE.'?category_id=foo')->assertUnprocessable();
        $this->getJson(self::ADMIN.'/tutorials?category_id='.$nested)->assertJsonCount(2, 'data');
        $this->getJson(self::ADMIN.'/tutorials?category_id=0')->assertJsonCount(1, 'data');
        $this->getJson(self::CATEGORIES.'?parent_id=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $main);
        $this->getJson(self::CATEGORIES.'?parent_id='.$main)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sub);
        $this->getJson(self::CATEGORIES.'?q=اتصال')->assertJsonCount(1, 'data');
        $this->getJson(self::ADMIN.'/schema')->assertJsonPath('resources.tutorial-categories.fields.1.key', 'parent_id');
    }

    public function test_reparenting_cannot_create_cycles_and_deletion_cannot_orphan_children_or_tutorials(): void
    {
        $this->getJson(self::CATEGORIES)->assertUnauthorized();
        $this->postJson(self::CATEGORIES, ['title' => 'Folder'])->assertUnauthorized();
        $this->admin();
        $a = $this->category('A');
        $b = $this->category('B', $a);
        $c = $this->category('C', $b);
        $d = $this->category('D');
        foreach ([$a, $c, 1234567] as $invalid) {
            $this->patchJson(self::CATEGORIES.'/'.$a, ['parent_id' => $invalid])->assertUnprocessable();
        }
        $this->patchJson(self::CATEGORIES.'/'.$b, ['parent_id' => $d])->assertOk();
        $this->getJson(self::BROWSE.'?category_id='.$b)->assertJsonPath('category.parent_id', $d)->assertJsonPath('data.0.id', $c);
        $this->deleteJson(self::CATEGORIES.'/'.$d)->assertUnprocessable();
        $id = $this->postJson(self::ADMIN.'/tutorials', ['title' => 'Lesson', 'video_url' => 'https://cdn.test/file.mp4', 'category_id' => $c])->assertCreated()->json('data.id');
        $this->deleteJson(self::CATEGORIES.'/'.$c)->assertUnprocessable();
        $this->patchJson(self::ADMIN.'/tutorials/'.$id, ['category_id' => 99999])->assertUnprocessable();
        $this->patchJson(self::ADMIN.'/tutorials/'.$id, ['title' => 'Edited'])->assertJsonPath('data.category_id', $c);
        $this->patchJson(self::ADMIN.'/tutorials/'.$id, ['category_id' => null])->assertOk()->assertJsonPath('data.category_id', null);
        $this->deleteJson(self::CATEGORIES.'/'.$c)->assertNoContent();
        $this->patchJson(self::CATEGORIES.'/'.$b, ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null);
        $this->deleteJson(self::CATEGORIES.'/'.$d)->assertNoContent();
    }

    public function test_categories_and_lessons_share_a_stable_paginated_list(): void
    {
        $this->admin();
        $late = $this->category('Late');
        $this->patchJson(self::CATEGORIES.'/'.$late, ['sort_order' => 9])->assertOk();
        foreach (range(1, 10) as $i) {
            $this->category('Folder '.$i);
        }
        $this->postJson(self::ADMIN.'/tutorials', ['title' => 'Lesson', 'video_url' => 'https://cdn.test/file.mp4'])->assertCreated();
        $this->getJson(self::BROWSE)->assertOk()->assertJsonCount(10, 'data')->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.title', 'Folder 1')->assertJsonPath('data.9.title', 'Folder 10');
        $this->getJson(self::BROWSE.'?page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('current_page', 2)
            ->assertJsonPath('data.0.title', 'Late')->assertJsonPath('data.1.title', 'Lesson');
    }

    public function test_web_admin_creates_nested_folders_and_moves_tutorials(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->actingAs($this->admin());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get('/admin/tutorial-categories')->assertOk()->assertSee('دسته‌های آموزش');
        $root = $this->category('پایه');
        Livewire::test(ManageTutorialCategories::class)
            ->callAction('create', ['title' => 'اندروید', 'parent_id' => $root, 'sort_order' => 1])->assertHasNoActionErrors();
        $sub = TutorialCategory::where('title', 'اندروید')->sole();
        $this->assertSame([$root => 'پایه', $sub->id => 'پایه / اندروید'], TutorialCategory::choices());
        $this->assertSame([], TutorialCategory::choices($root));
        Livewire::test(ManageTutorials::class)->callAction('create', [
            'title' => 'درس', 'source' => 'url', 'video_url' => 'https://cdn.test/file.mp4',
            'category_id' => $sub->id, 'sort_order' => 0, 'is_published' => true,
        ])->assertHasNoActionErrors();
        $lesson = Tutorial::sole();
        $this->assertSame($sub->id, $lesson->category_id);
        Livewire::test(ManageTutorialCategories::class)->callAction(TestAction::make('delete')->table($sub));
        $this->assertDatabaseHas('tutorial_categories', ['id' => $sub->id]);
        Livewire::test(ManageTutorials::class)->callAction(TestAction::make('edit')->table($lesson), ['category_id' => null])->assertHasNoActionErrors();
        $this->assertNull($lesson->refresh()->category_id);
        Livewire::test(ManageTutorialCategories::class)->callAction(TestAction::make('edit')->table($sub), ['parent_id' => null, 'title' => 'موبایل'])
            ->assertHasNoActionErrors();
        $this->getJson(self::CATEGORIES.'/'.$sub->id)->assertJsonPath('data.title', 'موبایل')->assertJsonPath('data.parent_id', null);
        Livewire::test(ManageTutorialCategories::class)->callAction(TestAction::make('delete')->table($sub));
        $this->assertDatabaseMissing('tutorial_categories', ['id' => $sub->id]);
    }
}

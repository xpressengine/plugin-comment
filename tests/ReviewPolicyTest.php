<?php

namespace Xpressengine\Plugins\Comment\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Permission\Grant;
use Xpressengine\Permission\Instance;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Handler;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\Plugins\Comment\ToggleMenus\Comments\DeleteItem;
use Xpressengine\User\Models\Guest;
use Xpressengine\User\Rating;

class ReviewPolicyTest extends ApplicationUserTestCase
{
    private function target($url, $author)
    {
        $id = DB::table('instance_route')->where('url', $url)->value('instance_id');
        $post = app('xe.board.handler')->add([
            'instance_id' => $id, 'slug' => bin2hex(random_bytes(7)), 'title' => 'Test',
            'content' => 'Article', 'allow_comment' => '1', '_hashTags' => [], '_files' => [],
        ], $author, app('xe.board.config')->get($id));
        return ['instance_id' => app('xe.comment')->getInstanceId($id), 'target_id' => $post->id,
            'target_type' => Board::class, 'target_author_id' => $author->id];
    }

    public function testManagerCanTrashOnlyOnManagedBoardWithoutAcquiringEditPermission()
    {
        $writer = $this->user();
        $member = $this->user();
        $manager = $this->user();
        $this->actingAs($writer);
        $handler = app('xe.comment');
        $board = app('xe.board.permission');
        $id = DB::table('instance_route')->where('url', 'board')->value('instance_id');
        $board->setByInstanceId($id, (new Grant)->setAction('manage', [
            Grant::RATING_TYPE => Rating::MANAGER, Grant::USER_TYPE => [$manager->id],
        ]));
        foreach (['board', 'notice'] as $url) {
            $this->actingAs($writer);
            $comment = $handler->create($this->target($url, $writer) + [
                'content' => 'Scoped moderation', 'display' => Comment::DISPLAY_VISIBLE, 'format' => Comment::FORMAT_NONE,
            ], $writer);
            $menu = app(DeleteItem::class);
            $menu->setArguments('comment', $comment->instance_id, $comment->id);
            $payload = ['instance_id' => $comment->instance_id, 'id' => $comment->id];
            $endpoint = route('comment::destroy', [], false);
            $this->actingAs($member);
            self::assertFalse($menu->allows());
            $this->postJson($endpoint, $payload)->assertUnauthorized();
            self::assertSame(Comment::STATUS_PUBLIC, $comment->fresh()->status);
            $this->actingAs($manager);
            self::assertFalse(Gate::allows('update', $comment));
            self::assertSame($url === 'board', $menu->allows());
            $this->postJson($endpoint, $payload)->assertStatus($url === 'board' ? 200 : 401);
            self::assertSame($url === 'board' ? Comment::STATUS_TRASH : Comment::STATUS_PUBLIC, $comment->fresh()->status);
        }
    }

    public function testBoardGrantDoesNotApplyToAMismatchedCommentInstance()
    {
        $writer = $this->user();
        $manager = $this->user();
        $this->actingAs($writer);
        $handler = app('xe.comment');
        $target = $this->target('board', $writer);
        $boardId = $handler->getTargetInstanceId($target['instance_id']);
        app('xe.board.permission')->setByInstanceId($boardId, (new Grant)->setAction('manage', [
            Grant::RATING_TYPE => Rating::MANAGER, Grant::USER_TYPE => [$manager->id],
        ]));
        $target['instance_id'] = $this->target('notice', $writer)['instance_id'];
        $comment = $handler->create($target + ['content' => 'Mismatched', 'format' => Comment::FORMAT_NONE], $writer);
        $this->actingAs($manager);
        self::assertFalse(Gate::allows('delete-visible', $comment));
        $this->postJson(route('comment::destroy', [], false), [
            'instance_id' => $comment->instance_id, 'id' => $comment->id,
        ])->assertUnauthorized();
        self::assertSame(Comment::STATUS_PUBLIC, $comment->fresh()->status);
    }

    public function testGuestSecretReplyRemainsPrivateWhenTheSettingChanges()
    {
        $author = $this->user();
        $this->actingAs($author);
        $target = $this->target('board', $author);
        $handler = app('xe.comment');
        $instance = $target['instance_id'];
        $handler->configure($instance, ['secret' => true, 'useApprove' => false]);
        app('xe.permission')->register($handler->getKeyForPerm($instance), (new Grant)->setAction('create', [
            Grant::RATING_TYPE => Rating::GUEST,
        ]));
        $parent = $handler->create($target + ['content' => 'Parent', 'format' => Comment::FORMAT_NONE], $author);
        auth()->guard()->logout();
        $form = route('comment::form', [], false);
        $reply = $target + ['mode' => 'reply', 'id' => $parent->id];
        $html = $this->getJson($form.'?'.http_build_query($reply))->assertOk()->json('html');
        self::assertStringContainsString('value="secret"', $html);
        $guest = ['writer' => 'Visitor', 'certify_key' => 'abc123', 'email' => 'guest@example.test'];
        $this->postJson(route('comment::store', [], false), $target + $guest + [
            'parent_id' => $parent->id, 'content' => 'Private reply', 'display' => 'secret',
        ])->assertOk();
        $comment = Comment::where('parent_id', $parent->id)->sole();
        self::assertSame(Comment::DISPLAY_SECRET, $comment->display);
        $edit = ['id' => $comment->id, 'instance_id' => $instance];
        $html = $this->getJson($form.'?'.http_build_query($edit + ['mode' => 'edit']))->assertOk()->json('html');
        self::assertMatchesRegularExpression('/<input[^>]+value="secret"[^>]+checked/', $html);
        $handler->configure($instance, ['secret' => false, 'useApprove' => false]);
        $this->postJson(route('comment::update', [], false), $edit + $guest + ['content' => 'Edited reply'])->assertOk();
        self::assertSame(Comment::DISPLAY_SECRET, $comment->fresh()->display);
    }

    public function testCommentAndReplyCountsMatchTheListAfterSubmission()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $handler = app('xe.comment');
        $instance = $target['instance_id'];
        $store = route('comment::store', [], false);
        $index = route('comment::index', $target, false);
        $handler->configure($instance, ['useApprove' => false, 'secret' => true]);
        $this->postJson($store, $target + ['content' => 'Public parent'])
            ->assertOk()->assertJsonPath('counted', true);
        $parent = Comment::where('instance_id', $instance)->where('user_id', $writer->id)->sole();
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 1);

        $handler->configure($instance, ['useApprove' => true, 'secret' => true]);
        foreach ([[], ['parent_id' => $parent->id, 'display' => 'secret']] as $options) {
            $this->postJson($store, $target + $options + ['content' => 'Pending text'])
                ->assertOk()->assertJsonPath('counted', false)->assertDontSee('Pending text');
            $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 1);
        }

        $handler->configure($instance, ['useApprove' => false, 'secret' => true]);
        $this->postJson($store, $target + ['parent_id' => $parent->id, 'content' => 'Public reply'])
            ->assertOk()->assertJsonPath('counted', true);
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 2);
    }

    public function testBlindRemovalKeepsTheThreadButNotTheParentInBoardAndListCounts()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $instance = $target['instance_id'];
        app('xe.comment')->configure($instance, [
            'useApprove' => false, 'removeType' => Handler::REMOVE_BLIND, 'reverse' => true,
        ]);
        $store = route('comment::store', [], false);
        $index = route('comment::index', $target, false);
        $post = Board::findOrFail($target['target_id']);
        $slug = $post->boardSlug->slug;
        $assertCounts = function (int $count) use ($post, $slug, $index) {
            self::assertSame($count, $post->fresh()->comment_count);
            $this->get('/board/'.$slug)->assertOk()->assertSeeText(xe_trans('board::comment_count').' '.$count)
                ->assertSee('comment-area-'.$post->getUid());
            return $this->getJson($index)->assertOk()->assertJsonPath('totalCount', $count);
        };

        $this->postJson($store, $target + ['content' => 'Thread parent'])->assertOk()->assertJsonPath('counted', true);
        $parent = Comment::where('user_id', $writer->id)->where('instance_id', $instance)->sole();
        $assertCounts(1)->assertSee('Thread parent');
        $this->postJson($store, $target + ['parent_id' => $parent->id, 'content' => 'Thread reply'])
            ->assertOk()->assertJsonPath('counted', true);
        $reply = Comment::where('parent_id', $parent->id)->sole();
        $assertCounts(2)->assertSee('Thread reply');

        $destroy = route('comment::destroy', [], false);
        $deletion = $this->postJson($destroy, ['instance_id' => $instance, 'id' => $parent->id])
            ->assertOk()->assertJsonPath('success', true)->assertDontSee('Thread parent');
        $thread = $assertCounts(1)->assertJsonPath('rowCount', 2)->assertDontSee('Thread parent')->assertSee('Thread reply');
        self::assertStringContainsString(xe_trans('comment::removeContent'), $thread->json('items'));
        $deletion->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 2)
            ->assertDontSee('__xe_comment_btn_edit')->assertDontSee('__xe_comment_btn_destroy');
        $page = $this->getJson($index.'&perPage=1')->assertOk()->assertJsonPath('hasMore', true)
            ->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 2)->assertDontSee('Thread reply');
        self::assertStringContainsString(xe_trans('comment::removeContent'), $page->json('items'));
        $this->getJson($index.'&perPage=1&offsetHead='.$parent->head.'&offsetReply='.$parent->reply)
            ->assertOk()->assertJsonPath('hasMore', false)->assertJsonPath('totalCount', 1)
            ->assertJsonPath('rowCount', 2)->assertSee('Thread reply');

        $this->postJson(route('comment::update', [], false), [
            'instance_id' => $instance, 'id' => $reply->id, 'content' => 'Edited reply',
        ])->assertOk()->assertJsonPath('totalCount', 1);
        $this->post('/board/update', [
            'id' => $post->id, 'slug' => $slug, 'title' => 'Edited post', 'content' => 'Edited article', 'allow_comment' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('Edited post', $post->fresh()->title);
        $assertCounts(1)->assertSee('Edited reply')->assertDontSee('Thread parent');

        $this->actingAs($this->user(Rating::SUPER));
        $this->post(route('comment::manage.restore', [], false), ['id' => [$parent->id]])->assertRedirect();
        $assertCounts(2)->assertSee('Thread parent')->assertSee('Edited reply');
        $this->postJson($destroy, ['instance_id' => $instance, 'id' => $reply->id])
            ->assertOk()->assertJsonMissingPath('items')->assertJsonPath('totalCount', 1);
        $assertCounts(1)->assertJsonPath('rowCount', 1)->assertDontSee('Edited reply');
    }

    public function testDeletingTheLastReplyDoesNotRestoreOrCountTheBlindParent()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $instance = $target['instance_id'];
        app('xe.comment')->configure($instance, ['useApprove' => false, 'removeType' => Handler::REMOVE_BLIND]);
        $store = route('comment::store', [], false);
        $this->postJson($store, $target + ['content' => 'Removed original'])->assertOk();
        $parent = Comment::where('instance_id', $instance)->where('user_id', $writer->id)->sole();
        foreach (['First child', 'Second child'] as $content) {
            $this->postJson($store, $target + ['parent_id' => $parent->id, 'content' => $content])->assertOk();
        }

        $replies = Comment::where('parent_id', $parent->id)->orderBy('reply')->get();
        foreach ([$parent, $replies[0], $replies[1]] as $i => $item) {
            $count = 2 - $i;
            $this->postJson(route('comment::destroy', [], false), ['id' => $item->id, 'instance_id' => $instance])
                ->assertOk()->assertJsonPath('success', true)->assertJsonPath('totalCount', $count);
            self::assertSame(Comment::STATUS_TRASH, $parent->fresh()->status);
            self::assertSame($count, Board::findOrFail($target['target_id'])->comment_count);
            $page = $this->getJson(route('comment::index', $target, false))->assertOk()
                ->assertJsonPath('totalCount', $count)->assertJsonPath('rowCount', $count + 1)
                ->assertDontSee('Removed original');
            self::assertStringContainsString(xe_trans('comment::removeContent'), $page->json('items'));
        }
        $page->assertDontSee('First child')->assertDontSee('Second child');
    }

    public function testBatchDeletionCountsRepliesOutsideTheLoadedPage()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $instance = $target['instance_id'];
        app('xe.comment')->configure($instance, [
            'useApprove' => false, 'removeType' => Handler::REMOVE_BATCH, 'reverse' => true, 'perPage' => 1,
        ]);
        $store = route('comment::store', [], false);
        $index = route('comment::index', $target, false);
        $this->postJson($store, $target + ['content' => 'Parent'])->assertOk()->assertJsonPath('totalCount', 1);
        $parent = Comment::where('instance_id', $instance)->where('user_id', $writer->id)->sole();
        $this->postJson($store, $target + ['content' => 'Reply', 'parent_id' => $parent->id])
            ->assertOk()->assertJsonPath('totalCount', 2);
        $this->getJson($index)->assertOk()->assertJsonPath('hasMore', true)->assertDontSee('Reply');
        $this->postJson(route('comment::destroy', [], false), ['id' => $parent->id, 'instance_id' => $instance])
            ->assertOk()->assertJsonMissingPath('items')->assertJsonPath('totalCount', 0)->assertJsonPath('rowCount', 0);
        self::assertSame(0, Board::findOrFail($target['target_id'])->comment_count);
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 0)->assertJsonPath('hasMore', false);
    }

    public function testRestoringABlindParentDoesNotPublishItsPrivateContent()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $instance = $target['instance_id'];
        $handler = app('xe.comment');
        $handler->configure($instance, ['secret' => true, 'useApprove' => false, 'removeType' => Handler::REMOVE_BLIND]);
        $store = route('comment::store', [], false);
        $index = route('comment::index', $target, false);
        $this->postJson($store, $target + ['display' => 'secret', 'content' => 'Private parent'])->assertOk();
        $parent = Comment::where('instance_id', $instance)->where('user_id', $writer->id)->sole();
        $this->postJson($store, $target + ['content' => 'Public child', 'parent_id' => $parent->id])->assertOk();
        $this->postJson(route('comment::destroy', [], false), ['id' => $parent->id, 'instance_id' => $instance])
            ->assertOk()->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 2)->assertDontSee('Private parent');
        $handler->restore($parent->fresh());
        auth()->guard()->logout();
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 2)
            ->assertSee('Public child')->assertDontSee('Private parent');
        $handler->reject($parent->fresh());
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 2)
            ->assertSee('Public child')->assertDontSee('Private parent');
        $handler->approve($parent->fresh());
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 2)->assertDontSee('Private parent');
    }

    public function testRejectedParentCannotExposeItsContentOrInflateASecretReplyCount()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        $target = $this->target('board', $writer);
        $handler = app('xe.comment');
        $handler->configure($target['instance_id'], ['useApprove' => false, 'secret' => true]);
        $store = route('comment::store', [], false);
        $this->postJson($store, $target + ['content' => 'Rejected parent'])->assertOk();
        $parent = Comment::where('instance_id', $target['instance_id'])->where('user_id', $writer->id)->sole();
        $this->postJson($store, $target + ['content' => 'Secret child', 'parent_id' => $parent->id, 'display' => 'secret'])
            ->assertOk()->assertJsonPath('counted', true);
        $handler->reject($parent);
        auth()->guard()->logout();
        self::assertSame(1, Board::findOrFail($target['target_id'])->comment_count);
        $response = $this->getJson(route('comment::index', $target, false))->assertOk()
            ->assertJsonPath('totalCount', 1)->assertJsonPath('rowCount', 2)
            ->assertDontSee('Rejected parent')->assertDontSee('Secret child');
        self::assertStringContainsString(xe_trans('comment::removeContent'), $response->json('items'));
        self::assertStringContainsString(xe_trans('comment::secretContent'), $response->json('items'));
    }

    public function testGuestModerationDoesNotPublishOrLoseExistingCommentsWhenToggled()
    {
        $admin = $this->user(Rating::SUPER);
        $this->actingAs($admin);
        $target = $this->target('board', $admin);
        $handler = app('xe.comment');
        $instance = $target['instance_id'];
        $index = route('comment::index', $target, false);
        auth()->guard()->logout();
        $guest = new Guest;
        $data = $target + ['writer' => 'Guest', 'certify_key' => bcrypt('abc123'), 'email' => 'guest@example.test',
            'display' => Comment::DISPLAY_VISIBLE, 'format' => Comment::FORMAT_NONE];
        $handler->configure($instance, ['useApprove' => false]);
        $handler->create($data + ['content' => 'visible-example'], $guest);
        $handler->configure($instance, ['useApprove' => true]);
        $waiting = $handler->create($data + ['content' => 'waiting-example'], $guest);
        self::assertSame(Comment::APPROVED_WAITING, $waiting->approved);
        $config = $handler->getConfig($instance);
        $data = [
            'items' => [$waiting], 'comment' => $waiting, 'config' => $config,
            'instanceId' => $instance, 'instance' => new Instance($handler->getKeyForPerm($instance)),
            'targetId' => $target['target_id'], 'targetType' => Board::class, 'fieldTypes' => [],
        ];
        $view = function ($name) use ($data) {
            return view()->file(base_path('plugins/comment/views/skin/user/default/' . $name . '.blade.php'), $data)->render();
        };
        $notice = $view('items');
        self::assertStringContainsString(xe_trans('comment::approveStatusWaiting'), $notice);
        self::assertStringNotContainsString('waiting-example', $notice);
        foreach (['create', 'reply'] as $name) {
            $config->set('secret', false);
            self::assertStringNotContainsString('value="secret"', $view($name));
            $config->set('secret', true);
            self::assertStringContainsString('value="secret"', $view($name));
        }
        foreach ([true, false, true] as $approve) {
            $handler->configure($instance, ['useApprove' => $approve]);
            $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 1)
                ->assertSee('visible-example')->assertDontSee('waiting-example');
        }
        $this->actingAs($admin);
        $this->get(route('comment::manage.index', [], false))->assertOk()->assertSee('visible-example')->assertSee('waiting-example');
        $handler->approve($waiting);
        auth()->guard()->logout();
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 2)
            ->assertSee('visible-example')->assertSee('waiting-example');
    }
}

<?php

namespace Xpressengine\Plugins\Comment\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Permission\Grant;
use Xpressengine\Permission\Instance;
use Xpressengine\Plugins\Board\Models\Board;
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
            $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 1);
        }

        $handler->configure($instance, ['useApprove' => false, 'secret' => true]);
        $this->postJson($store, $target + ['parent_id' => $parent->id, 'content' => 'Public reply'])
            ->assertOk()->assertJsonPath('counted', true);
        $this->getJson($index)->assertOk()->assertJsonPath('totalCount', 2);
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

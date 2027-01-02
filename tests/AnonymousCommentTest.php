<?php

namespace Xpressengine\Plugins\Comment\Tests;

use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Permission\Instance;
use Xpressengine\Plugins\Board\Components\Modules\BoardModule;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\Support\Notifications\Notice;
use Xpressengine\User\Models\User;

class AnonymousCommentTest extends ApplicationUserTestCase
{
    private function article($mode, $alarm = false)
    {
        $owner = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($owner);
        $id = DB::table('instance_route')->where('url', 'board')->value('instance_id');
        $this->mode($id, $mode);
        $post = app('xe.board.handler')->add([
            'instance_id' => $id, 'title' => 'Comments', 'slug' => bin2hex(random_bytes(8)),
            'content' => 'Discussion', '_hashTags' => [], '_files' => [], 'use_alarm' => $alarm ? '1' : '0',
            'allow_comment' => '1',
        ], $owner, app('xe.board.config')->get($id));
        $instance = app('xe.comment')->getInstanceId($id);
        app('xe.comment')->configure($instance, ['secret' => true]);
        return ['target_type' => Board::class, 'target_id' => $post->id, 'instance_id' => $instance];
    }

    private function mode($id, $mode)
    {
        $configs = app('xe.board.config');
        $config = $configs->get($id);
        $config->set('anonymity', $mode)->set('anonymityName', 'AnonymousReviewer');
        $configs->modify($config);
    }

    public function testForcedIdentityIsNotExposedByResponsesEditsOrNotifications()
    {
        $messages = [];
        Event::listen(NotificationSending::class, function ($event) use (&$messages) {
            if ($event->notification instanceof Notice) {
                $messages[] = $event->notification->toMail($event->notifiable)->viewData['contents'];
            }
            return false;
        });
        BoardModule::registerCommentAlarmIntercept();
        $target = $this->article('use', true);
        $writer = $this->user();
        $reader = $this->user();
        $this->actingAs($writer);
        $create = route('comment::store', [], false);
        $this->postJson($create, $target + ['content' => 'Private identity', 'allow_anonymity' => '0'])
            ->assertOk()->assertSee('AnonymousReviewer')->assertDontSee($writer->id)->assertDontSee($writer->display_name);
        $comment = Comment::where('instance_id', $target['instance_id'])->where('user_id', $writer->id)->sole();
        self::assertTrue($comment->isAnonymous());
        self::assertNull($comment->getAuthor()->getId());
        self::assertStringNotContainsString($writer->id, $comment->load('author', 'user')->toJson());
        self::assertCount(1, $messages);
        self::assertStringContainsString('AnonymousReviewer', $messages[0]);
        self::assertStringNotContainsString($writer->display_name, $messages[0]);
        $this->mode($comment->getTarget()->getInstanceId(), 'disuse');
        $payload = ['id' => $comment->id, 'instance_id' => $target['instance_id']];
        $this->postJson(route('comment::update', [], false), $payload + [
            'content' => 'Edited text', 'user_id' => $reader->id, 'user_type' => 'user', 'writer' => 'Leaked',
        ])->assertOk()->assertSee('AnonymousReviewer')->assertDontSee('Leaked');
        self::assertSame($writer->id, $comment->fresh()->user_id);
        $this->actingAs($reader);
        $this->getJson(route('comment::index', $target, false))->assertOk()->assertSee('Edited text')
            ->assertDontSee($writer->id)->assertDontSee($writer->display_name)->assertDontSee('__xe_user');
        $this->postJson(route('comment::update', [], false), $payload + ['content' => 'Other writer'])->assertUnauthorized();
        $this->postJson(route('comment::destroy', [], false), $payload)->assertUnauthorized();
        $this->actingAs($writer);
        $this->postJson(route('comment::destroy', [], false), $payload)->assertOk();
    }

    public function testGeneratedSkinDoesNotExposeAnAnonymousAuthorsProfile()
    {
        $target = $this->article('choose');
        $writer = $this->user();
        $handler = app('xe.comment');
        $instance = $target['instance_id'];
        $args = $target + ['target_author_id' => auth()->id(), 'format' => Comment::FORMAT_NONE];
        $public = $handler->create($args + ['content' => 'Public comment'], $writer);
        $anonymous = $handler->create($args + [
            'content' => 'Anonymous reply', 'parent_id' => $public->id, 'allow_anonymity' => '1',
        ], $writer);
        $this->actingAs($this->user());
        $template = file_get_contents(__DIR__.'/../src/Console/stubs/commentSkin/views/items.blade.stub');
        $render = function ($comment) use ($handler, $instance, $template) {
            return Blade::render($template, [
                'items' => [$comment], 'config' => $handler->getConfig($instance), 'fieldTypes' => [],
                'instance' => new Instance($handler->getKeyForPerm($instance)),
            ]);
        };

        $html = $render($anonymous->load('author'));
        self::assertStringContainsString('AnonymousReviewer', $html);
        self::assertStringNotContainsString($writer->id, $html);
        self::assertStringNotContainsString($writer->display_name, $html);
        self::assertStringNotContainsString('__xe_user', $html);
        self::assertStringNotContainsString('<img', $html);

        $html = $render($public);
        self::assertStringContainsString('/@'.$writer->id, $html);
        self::assertStringContainsString($writer->display_name, $html);
    }

    public function testOptionalRepliesAreIndependentAndDisabledBoardsRejectStaleOptIn()
    {
        $target = $this->article('choose');
        $writer = $this->user();
        $this->actingAs($writer);
        $form = route('comment::form', [], false);
        $this->getJson($form . '?' . http_build_query($target + ['mode' => 'create']))->assertOk()->assertSee('allow_anonymity');
        $create = route('comment::store', [], false);
        $this->postJson($create, $target + ['content' => 'Ordinary parent'])->assertOk()->assertSee($writer->display_name);
        $parent = Comment::where('instance_id', $target['instance_id'])->where('user_id', $writer->id)->sole();
        $this->getJson($form . '?' . http_build_query($target + ['mode' => 'reply', 'id' => $parent->id]))
            ->assertOk()->assertSee('allow_anonymity');
        $this->postJson($create, $target + [
            'parent_id' => $parent->id, 'content' => 'Secret reply', 'display' => 'secret', 'allow_anonymity' => '1',
        ])->assertOk()->assertSee('AnonymousReviewer')->assertDontSee($writer->display_name);
        $reply = Comment::where('parent_id', $parent->id)->sole();
        self::assertSame(Comment::DISPLAY_SECRET, $reply->display);
        self::assertTrue(Gate::allows('read', $reply));
        self::assertTrue(Gate::allows('update', $reply));
        $this->actingAs($this->user());
        self::assertFalse(Gate::allows('read', $reply));
        self::assertFalse(Gate::allows('delete', $reply));
        $this->mode($parent->getTarget()->getInstanceId(), 'disuse');
        $this->actingAs($writer);
        $this->getJson($form . '?' . http_build_query($target + ['mode' => 'create']))->assertOk()->assertDontSee('allow_anonymity');
        $this->postJson($create, $target + [
            'content' => 'Stale choice', 'allow_anonymity' => '1',
        ])->assertUnprocessable();
        self::assertFalse(Comment::where('instance_id', $target['instance_id'])->where('content', 'Stale choice')->exists());
        $this->postJson($create, $target + [
            'content' => 'Disabled case', 'user_type' => 'anonymity',
        ])->assertOk()->assertSee($writer->display_name)->assertDontSee('AnonymousReviewer');
        self::assertTrue($reply->fresh()->isAnonymous());
        self::assertFalse($parent->fresh()->isAnonymous());
    }
}

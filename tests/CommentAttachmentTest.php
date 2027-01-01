<?php

namespace Xpressengine\Plugins\Comment\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ApplicationUserTestCase;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;

class CommentAttachmentTest extends ApplicationUserTestCase
{
    public function testEditingACommentOrReplyKeepsOtherAttachmentSources()
    {
        $writer = $this->user();
        $this->actingAs($writer);
        Storage::fake('private');
        $storage = app('xe.storage');
        $id = DB::table('instance_route')->where('url', 'board')->value('instance_id');
        $post = app('xe.board.handler')->add([
            'instance_id' => $id, 'title' => 'Article', 'slug' => bin2hex(random_bytes(8)),
            'content' => 'Discussion', '_hashTags' => [], 'allow_comment' => '1',
        ], $writer, app('xe.board.config')->get($id));
        $instance = app('xe.comment')->getInstanceId($id);
        $target = ['target_type' => Board::class, 'target_id' => $post->id, 'instance_id' => $instance];
        foreach (['comment', 'reply'] as $name) {
            $file = $storage->create('body', 'media_library', 'body.txt', 'private', null, $writer);
            $external = $storage->create('outside', 'editor', 'outside.txt', 'private', null, $writer);
            $other = $storage->create('other', 'editor', 'other.txt', 'private', null, $writer);
            $this->postJson(route('comment::store', [], false), $target + [
                'content' => $name, '_files' => [$file->id],
            ])->assertOk();
            $comment = Comment::where('instance_id', $instance)->where('content', $name)->sole();
            $storage->bind($comment->id, $external);
            $storage->syncEditor($comment->id, 'other-editor', [$other->id]);
            $params = ['id' => $comment->id, 'instance_id' => $instance];
            $url = route('comment::form', ['mode' => 'edit'] + $params, false);
            $files = $this->getJson($url)->assertOk()->json('etc.files');
            self::assertSame([$file->id], array_column($files, 'id'));
            $this->postJson(route('comment::update', [], false), $params + [
                'content' => 'Edited '.$name, '_files' => [],
            ])->assertOk();
            self::assertFalse($storage->isAttached($comment->id, $file));
            foreach ([$external, $other] as $kept) {
                self::assertTrue($storage->isAttached($comment->id, $kept));
                self::assertSame(1, (int) $kept->fresh()->use_count);
            }
            $target['parent_id'] = $comment->id;
        }
    }
}

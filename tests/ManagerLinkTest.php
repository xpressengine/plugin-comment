<?php

namespace Xpressengine\Plugins\Comment\Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Xpressengine\Plugins\Board\Models\Board;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\User\Models\User;

class ManagerLinkTest extends TestCase
{
    use DatabaseTransactions;

    public function testOnlyLinksToExistingArticlesInTheCurrentMenu()
    {
        $author = User::where('login_id', 'admin')->firstOrFail();
        $this->actingAs($author);
        $articles = [];
        foreach (['board', 'notice'] as $url) {
            $id = DB::table('instance_route')->where('url', $url)->value('instance_id');
            $articles[$url] = app('xe.board.handler')->add([
                'instance_id' => $id, 'slug' => bin2hex(random_bytes(8)), 'title' => 'Original',
                'content' => 'Article', 'allow_comment' => '1', '_hashTags' => [],
            ], $author, app('xe.board.config')->get($id));
        }

        $handler = app('xe.comment');
        $article = $articles['board'];
        $comments = [];
        foreach (['valid', 'deleted', 'unmapped', 'mismatched'] as $case) {
            $comments[$case] = $handler->create([
                'instance_id' => $handler->getInstanceId($article->getInstanceId()),
                'target_type' => Board::class, 'target_id' => $article->id,
                'target_author_id' => $author->id, 'content' => 'Comment '.$case,
                'display' => Comment::DISPLAY_VISIBLE, 'format' => Comment::FORMAT_NONE,
            ], $author);
        }
        $comments['deleted']->target()->update(['target_id' => app('xe.keygen')->generate()]);
        $comments['unmapped']->target()->delete();
        $comments['mismatched']->target()->update(['target_id' => $articles['notice']->id]);

        $list = route('comment::manage.index', [], false);
        $response = $this->get($list)->assertOk();
        $response->assertSee('#comment-'.$comments['valid']->id, false);
        foreach (['deleted', 'unmapped', 'mismatched'] as $case) {
            $response->assertSeeText('Comment '.$case)->assertDontSee('#comment-'.$comments[$case]->id, false);
        }

        DB::table('instance_route')->where('instance_id', $article->getInstanceId())->delete();
        $this->get($list)->assertOk()->assertSeeText('Comment valid')
            ->assertDontSee('#comment-'.$comments['valid']->id, false);
    }
}

<?php

namespace Xpressengine\Plugins\Comment\Tests;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;
use Xpressengine\Config\ConfigEntity;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\Plugins\Comment\Models\Target;
use Xpressengine\User\Models\User;

class CommentFormTest extends TestCase
{
    public function testSecretLabelsAreLocalToEachOpenForm()
    {
        $this->actingAs(User::where('login_id', 'admin')->firstOrFail());
        $comment = new Comment;
        $comment->forceFill(['id' => 'edit', 'instance_id' => 'comments', 'display' => Comment::DISPLAY_SECRET]);
        $comment->setRelation('target', new Target(['target_id' => 'post']));
        $data = [
            'comment' => $comment, 'instanceId' => 'comments', 'targetId' => 'post',
            'targetType' => 'board', 'config' => (new ConfigEntity)->set('secret', true), 'fieldTypes' => [],
        ];
        $html = '';
        foreach (['create', 'reply', 'edit', 'reply'] as $form) {
            $html .= view()->file(__DIR__.'/../views/skin/user/default/'.$form.'.blade.php', $data)->render();
        }

        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $inputs = $xpath->query('//input[@name="display" and @value="secret"]');
        self::assertSame(4, $inputs->length);
        foreach ($inputs as $index => $input) {
            $id = $input->getAttribute('id');
            self::assertNotEmpty($id);
            self::assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length);
            self::assertSame($id, $xpath->evaluate('string(../label/@for)', $input));
            self::assertSame($index === 2, $input->hasAttribute('checked'));
        }
    }
}

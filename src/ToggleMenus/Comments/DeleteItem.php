<?php

declare(strict_types=1);

namespace Xpressengine\Plugins\Comment\ToggleMenus\Comments;

use Xpressengine\Plugins\Comment\Plugin as CommentPlugin;
use Xpressengine\Plugins\Comment\Models\Comment;
use Xpressengine\ToggleMenu\AbstractToggleMenu;

/**
 * Class DeleteItem
 *
 * @package Xpressengine\Plugins\Comment\ToggleMenus\Comments
 */
class DeleteItem extends AbstractToggleMenu
{
    /**
     * Delete Toggle Item's title
     *
     * @return string
     */
    public static function getTitle(): string
    {
        return xe_trans('xe::moveToTrash');
    }

    /**
     * Delete Toggle Item's text
     *
     * @return string
     */
    public function getText(): string
    {
        return static::getTitle();
    }

    /**
     * getType
     *
     * @return string
     */
    public function getType(): string
    {
        return static::MENUTYPE_EXEC;
    }

    /**
     * getAction
     *
     * @return string
     */
    public function getAction(): string
    {
        return sprintf('CommentToggleMenu.delete(event, "%s")', $this->identifier);
    }

    /**
     * getScript
     *
     * @return string
     */
    public function getScript(): string
    {
        return CommentPlugin::asset('assets/js/toggleMenu.js');
    }

    /**
     * Delete Toggle Item's Allows
     *
     * @return bool
     */
    public function allows(): bool
    {
        return \Gate::allows('delete-visible', Comment::findOrFail($this->identifier));
    }
}
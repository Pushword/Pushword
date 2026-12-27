<?php

declare(strict_types=1);

namespace Pushword\TemplateEditor\EventSubscriber;

use Pushword\Admin\Menu\AbstractRouteMenuItemSubscriber;

final readonly class AdminMenuItemSubscriber extends AbstractRouteMenuItemSubscriber
{
    public function __construct()
    {
        parent::__construct('template_editorTitle', 'fa fa-code', 'admin_template_editor_list', 200, 'ROLE_PUSHWORD_ADMIN');
    }
}

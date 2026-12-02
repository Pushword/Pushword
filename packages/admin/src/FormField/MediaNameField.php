<?php

declare(strict_types=1);

namespace Pushword\Admin\FormField;

use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Pushword\Core\Entity\Media;

/**
 * @extends AbstractField<Media>
 */
final class MediaNameField extends AbstractField
{
    public function getEasyAdminField(): TextField
    {
        return TextField::new('alt', 'adminMediaAltLabel')
            ->onlyOnForms()
            ->setFormTypeOptions([
                'required' => null !== $this->admin->getSubject()->id,
                'help_html' => true,
                'help' => 'adminMediaAltHelp',
                'context_help' => true,
                'attr' => ['ismedia' => 1, 'class' => 'col-md-6'],
            ]);
    }
}

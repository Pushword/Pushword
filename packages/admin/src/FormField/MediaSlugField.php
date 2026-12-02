<?php

declare(strict_types=1);

namespace Pushword\Admin\FormField;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use Pushword\Core\Entity\Media;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * @extends AbstractField<Media>
 */
class MediaSlugField extends AbstractField
{
    public function getEasyAdminField(): ?FieldInterface
    {
        $hasSlug = '' !== $this->admin->getSubject()->getSlug();

        return $this->buildEasyAdminField('slugForce', TextType::class, [
            'label' => 'adminPageSlugLabel',
            'help_html' => true,
            'required' => false,
            'help' => $hasSlug
                ? sprintf(
                    <<<'HTML'
                    <button type="button" class="btn btn-link px-0 text-decoration-underline" onclick="toggleDisabled()" id="disabledLinkSlug">%s</button>
                    <script>function toggleDisabled() {
                        const slugField = document.querySelector(".slug_disabled");
                        slugField.removeAttribute("disabled");
                        slugField.focus();
                        document.getElementById("disabledLinkSlug").remove();
                    }</script>
                    <small class="d-block">%s</small>
                    HTML,
                    $this->admin->getTranslator()->trans('adminMediaEditSlug'),
                    $this->admin->getTranslator()->trans('adminMediaSlugWarning'),
                )
                : 'adminPageSlugHelp',
            'attr' => [
                'class' => 'slug_disabled',
                ($hasSlug ? 'disabled' : 't') => '',
            ],
        ]);
    }
}

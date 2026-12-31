<?php

declare(strict_types=1);

use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use Pushword\Admin\Crud\PageCrudExtensionInterface;
use Pushword\Api\Controller\ApiControllerInterface;
use Pushword\Core\PushwordCoreBundle;
use Pushword\Newsletter\Controller\Api\AudienceApiController;
use Pushword\Newsletter\Controller\Api\AutomationApiController;
use Pushword\Newsletter\Controller\Api\CampaignApiController;
use Pushword\Newsletter\Controller\Api\ContactApiController;
use Pushword\Newsletter\Controller\Api\EmailBlockApiController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure();

    $apiAvailable = interface_exists(ApiControllerInterface::class);
    $apiExclude = $apiAvailable ? [] : [__DIR__.'/../Controller/Api'];

    $services->load('Pushword\Newsletter\\', __DIR__.'/../*')
        ->exclude([
            __DIR__.'/../'.PushwordCoreBundle::SERVICE_AUTOLOAD_EXCLUDE_PATH,
            __DIR__.'/../Admin',
            __DIR__.'/../Bounce',
            __DIR__.'/../Click/ClickPayload.php',
            __DIR__.'/../Click/LinkMetadata.php',
            __DIR__.'/../Content/PageCriteria.php',
            __DIR__.'/../Criteria/CriteriaLabel.php',
            __DIR__.'/../Trigger/TriggerSourceLabel.php',
            __DIR__.'/../Enum',
            __DIR__.'/../Delivery/SendContext.php',
            __DIR__.'/../Block/BlockContext.php',
            __DIR__.'/../Block/BlockContent.php',
            __DIR__.'/../Delivery/DeliveryNotification.php',
            __DIR__.'/../Click/QualifyClick.php',
            __DIR__.'/../Statistics/Metric.php',
            __DIR__.'/../Statistics/Report.php',
            __DIR__.'/../Statistics/ReportQuery.php',
            __DIR__.'/../Statistics/MessageObservations.php',
            __DIR__.'/../Statistics/ObservedMessage.php',
            __DIR__.'/../Statistics/ObservedEvent.php',
            __DIR__.'/../Statistics/ObservationCoverage.php',
            __DIR__.'/../Statistics/LinkReport.php',
            __DIR__.'/../Event',
            __DIR__.'/../Inbox/IncomingImage.php',
            __DIR__.'/../Inbox/IncomingMail.php',
            __DIR__.'/../Validation/CampaignValidationFailed.php',
            __DIR__.'/../Repository/DQL',
            __DIR__.'/../Segment/SegmentCriteria.php',
            __DIR__.'/../Segment/SegmentException.php',
            __DIR__.'/../Service/MergeException.php',
            __DIR__.'/../Trigger/TriggerOccurrence.php',
            __DIR__.'/../Utm/UtmTag.php',
            __DIR__.'/../Validator/ValidTriggerWhen.php',
            ...$apiExclude,
        ]);

    // Admin integration is optional: only wire it when EasyAdmin is installed.
    if (class_exists(AbstractCrudController::class)) {
        $services->load('Pushword\Newsletter\Admin\\', __DIR__.'/../Admin')
            ->exclude(interface_exists(PageCrudExtensionInterface::class) ? [] : [__DIR__.'/../Admin/PageCrudExtension.php']);
    }

    if ($apiAvailable) {
        $services->set(EmailBlockApiController::class)
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('pushword.api.controller');
        $services->set(AudienceApiController::class)
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('pushword.api.controller');
        $services->set(ContactApiController::class)
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('pushword.api.controller');
        $services->set(CampaignApiController::class)
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('pushword.api.controller');
        $services->set(AutomationApiController::class)
            ->autowire()
            ->tag('controller.service_arguments')
            ->tag('pushword.api.controller');
    }
};

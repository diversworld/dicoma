<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\FrontendPublication;
use App\Service\FrontendPublicationAccess;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final class FrontendPublicationSubscriber implements EventSubscriberInterface
{
    private const PORTAL_ROUTES = [
        'member_messages' => FrontendPublication::MESSAGES,
        'member_message_new' => FrontendPublication::MESSAGES,
        'member_message_show' => FrontendPublication::MESSAGES,
    ];

    public function __construct(private readonly FrontendPublicationAccess $publication) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController'];
    }

    public function onController(ControllerEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        $feature = is_string($route) ? (self::PORTAL_ROUTES[$route] ?? null) : null;
        if ($feature !== null && !$this->publication->portalEnabled($feature)) {
            throw new NotFoundHttpException('Diese Funktion ist im Portal nicht veröffentlicht.');
        }
    }
}

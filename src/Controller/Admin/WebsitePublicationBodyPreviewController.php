<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\PermissionAction;
use App\Security\EditorialAccess;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class WebsitePublicationBodyPreviewController
{
    public function __construct(
        private readonly EditorialAccess $access,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.post_sanitizer')] private readonly HtmlSanitizerInterface $sanitizer,
    ) {}

    #[Route(
        '/admin/{_locale}/api/editorial/body-preview',
        name: 'admin_editorial_body_preview',
        requirements: ['_locale' => 'de|en|fr|es'],
        defaults: ['_locale' => 'de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->access->can(PermissionAction::READ) && !$this->access->can(PermissionAction::CREATE) && !$this->access->can(PermissionAction::EDIT)) {
            return new JsonResponse(['error' => 'Keine Berechtigung.'], 403);
        }

        if (!$request->isXmlHttpRequest()) {
            throw new BadRequestHttpException('Vorschau ist nur per AJAX erlaubt.');
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            throw new BadRequestHttpException('Ungültige Vorschau-Daten.');
        }
        $html = $payload['html'] ?? '';
        if (!is_string($html)) {
            throw new BadRequestHttpException('Ungültiger HTML-Inhalt.');
        }

        $html = trim($html);
        if ($html !== '' && mb_strlen($html) > 60000) {
            throw new BadRequestHttpException('Vorschau-Inhalt ist zu lang.');
        }

        return new JsonResponse([
            'html' => $this->sanitizer->sanitize($html),
        ]);
    }
}


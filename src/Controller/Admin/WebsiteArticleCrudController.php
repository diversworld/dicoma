<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class WebsiteArticleCrudController extends WebsitePublicationCrudController
{
    protected function kind(): string { return 'article'; }
}

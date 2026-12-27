<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\Exception\DomainException;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Session\SessionManager;

final class PageController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly PostRepositoryInterface $posts,
        private readonly SeoMetaRepositoryInterface $seoMeta,
        private readonly SeoState $seoState,
        private readonly ?SessionManager $session = null,
        private readonly ?SubscriberRepositoryInterface $subscribers = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $slug = new Slug($args['slug']);
        } catch (DomainException) {
            return $this->twig->render($response->withStatus(404), 'errors/404.twig');
        }

        $page = $this->posts->findBySlug($slug, 'page');

        if ($page === null || !in_array($page->getStatus(), ['published', 'unlisted'], true) || $page->isExpired()) {
            return $this->twig->render($response->withStatus(404), 'errors/404.twig');
        }

        $seo = $this->seoMeta->findByEntity('page', $page->getId());
        $this->seoState->set($seo, $page);

        $accessTags = $page->getAccessTags();
        $hasAccess  = true;
        if (!empty($accessTags)) {
            $hasAccess = false;
            if ($this->session !== null && $this->subscribers !== null) {
                $uid = $this->session->get('user_id');
                if ($uid !== null) {
                    $subscriber = $this->subscribers->findByUserId((int) $uid);
                    if ($subscriber !== null) {
                        $hasAccess = !empty(array_intersect($accessTags, $subscriber->getTags()));
                    }
                }
            }
        }

        return $this->twig->render($response, 'page.twig', [
            'page'        => $page,
            'seo'         => $seo,
            'has_access'  => $hasAccess,
            'access_tags' => $accessTags,
        ]);
    }
}

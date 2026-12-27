<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;
use ValeApp\Domain\Content\Entity\Post;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;

#[CoversNothing]
final class PageLifecycleEventsTest extends AdminContentTestCase
{
    public function testCreatingPublishedPageDispatchesEvents(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $events    = $this->app->getContainer()->get(EventDispatcherInterface::class);
        $created   = [];
        $published = [];
        $events->addAction('post.created', static function (Post $post) use (&$created): void {
            $created[] = (string) $post->getTitle();
        });
        $events->addAction('post.published', static function (Post $post) use (&$published): void {
            $published[] = (string) $post->getTitle();
        });

        $response = $this->send('POST', '/admin/pages', [
            'title'         => 'Event Page',
            'slug'          => 'event-page-' . bin2hex(random_bytes(3)),
            'body'          => '<p>Body</p>',
            'status'        => 'published',
            'language'      => 'en',
            'page_template' => 'standard',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertContains('Event Page', $created);
        self::assertContains('Event Page', $published);
    }

    public function testUpdatingPageDispatchesPostUpdated(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);
        $pageId = $this->insertPost('page', 'published', $actor, [
            'title' => 'Before Update',
            'slug'  => 'before-update-' . bin2hex(random_bytes(3)),
        ]);

        $events  = $this->app->getContainer()->get(EventDispatcherInterface::class);
        $updated = [];
        $events->addAction('post.updated', static function (Post $post) use (&$updated): void {
            $updated[] = (string) $post->getTitle();
        });

        $response = $this->send('PUT', '/admin/pages/' . $pageId, [
            'title'         => 'After Update',
            'slug'          => (string) $this->db->fetchOne('SELECT slug FROM ' . VL_DB_PREFIX . 'posts WHERE id = ?', [$pageId]),
            'body'          => '<p>Changed</p>',
            'status'        => 'published',
            'language'      => 'en',
            'page_template' => 'standard',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertContains('After Update', $updated);
    }

    public function testDeletingPageDispatchesPostDeleted(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);
        $pageId = $this->insertPost('page', 'published', $actor);

        $events  = $this->app->getContainer()->get(EventDispatcherInterface::class);
        $deleted = [];
        $events->addAction('post.deleted', static function (Post $post) use (&$deleted): void {
            $deleted[] = (int) $post->getId();
        });

        $response = $this->send('DELETE', '/admin/pages/' . $pageId, null, $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertContains($pageId, $deleted);
    }

    public function testRestoringRevisionDispatchesPostUpdated(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);
        $postId = $this->insertPost('post', 'published', $actor, ['body' => '<p>Current</p>']);
        $revId  = $this->insertRevision($postId, $actor, 'Old Title', '<p>Restored body</p>');

        $events  = $this->app->getContainer()->get(EventDispatcherInterface::class);
        $updated = [];
        $events->addAction('post.updated', static function (Post $post) use (&$updated): void {
            $updated[] = (int) $post->getId();
        });

        $response = $this->send('POST', '/admin/posts/' . $postId . '/revisions/' . $revId . '/restore', [], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertContains($postId, $updated);
    }
}

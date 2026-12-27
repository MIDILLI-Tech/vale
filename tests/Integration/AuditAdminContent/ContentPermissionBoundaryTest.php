<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class ContentPermissionBoundaryTest extends AdminContentTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Register a custom content type so route guards include cpt.portfolio.* permissions.
        $pdo = new \PDO('sqlite:' . self::$testDbPath);
        $pdo->exec("INSERT INTO vl_content_types (slug, route_prefix, name, description, icon, supports, field_schema, is_system, is_active, created_at)
            VALUES ('portfolio', NULL, 'Portfolio', NULL, 'document-text', '[\"title\",\"editor\",\"categories\",\"tags\",\"revisions\"]', '[]', 0, 1, '2026-01-01 00:00:00')");
        $pdo = null;
    }

    public function testCptListPermissionAloneCannotListBlogPosts(): void
    {
        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list']);

        self::assertSame(403, $this->send('GET', '/admin/posts')->getStatusCode());
        self::assertSame(403, $this->send('GET', '/admin/posts?content_type=all')->getStatusCode());

        $allowed = $this->send('GET', '/admin/posts?content_type=portfolio');
        self::assertSame(200, $allowed->getStatusCode());
    }

    public function testCptListPermissionAloneCannotReadBlogPostJson(): void
    {
        $author = $this->createUser('author');
        $postId = $this->insertPost('post', 'published', $author, ['body' => 'SECRET-POST-BODY']);

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list']);

        $response = $this->send('GET', '/admin/posts/' . $postId . '/json');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('SECRET-POST-BODY', (string) $response->getBody());
    }

    public function testPostsListPermissionCannotReadPageJson(): void
    {
        $author = $this->createUser('editor');
        $pageId = $this->insertPost('page', 'published', $author, ['body' => 'SECRET-PAGE-BODY']);

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['posts.list']);

        $response = $this->send('GET', '/admin/posts/' . $pageId . '/json');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('SECRET-PAGE-BODY', (string) $response->getBody());
    }

    public function testListJsonOnlyReturnsPermittedContentTypes(): void
    {
        $author = $this->createUser('editor');
        $this->insertPost('page', 'published', $author, ['title' => 'HIDDEN-PAGE-TITLE']);
        $this->insertPost('post', 'published', $author, ['title' => 'HIDDEN-POST-TITLE']);
        $this->insertPost('portfolio', 'published', $author, ['title' => 'VISIBLE-PORTFOLIO-TITLE']);

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list']);

        $all    = json_decode((string) $this->send('GET', '/admin/posts/list-json')->getBody(), true);
        $titles = array_column($all['items'] ?? [], 'title');
        self::assertNotContains('HIDDEN-PAGE-TITLE', $titles);
        self::assertNotContains('HIDDEN-POST-TITLE', $titles);
        self::assertContains('VISIBLE-PORTFOLIO-TITLE', $titles);

        $pages = json_decode((string) $this->send('GET', '/admin/posts/list-json?type=page')->getBody(), true);
        self::assertSame([], $pages['items'] ?? null);
    }

    public function testStorePageRequiresPagesPublishPermission(): void
    {
        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', [
            'posts.list', 'posts.create', 'posts.edit', 'posts.publish',
            'pages.list', 'pages.create',
        ]);

        $response = $this->send('POST', '/admin/posts', [
            'title'        => 'Published Through Posts Route',
            'slug'         => 'published-through-posts-route-' . bin2hex(random_bytes(3)),
            'body'         => '<p>Body</p>',
            'status'       => 'published',
            'content_type' => 'page',
            'language'     => 'en',
        ], $this->csrfHeaders());

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . "posts WHERE title = 'Published Through Posts Route'"
        ));
    }

    public function testStoreCustomTypeRequiresItsOwnPublishPermission(): void
    {
        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['posts.list', 'posts.create', 'posts.publish', 'cpt.portfolio.create']);

        $response = $this->send('POST', '/admin/posts', [
            'title'        => 'Published Portfolio',
            'slug'         => 'published-portfolio-' . bin2hex(random_bytes(3)),
            'body'         => '<p>Body</p>',
            'status'       => 'published',
            'content_type' => 'portfolio',
            'language'     => 'en',
        ], $this->csrfHeaders());

        self::assertSame(403, $response->getStatusCode());
    }

    public function testUpdatePageRequiresPagesPublishPermission(): void
    {
        $actor  = $this->createUser('editor');
        $pageId = $this->insertPost('page', 'draft', $actor, [
            'title' => 'Draft Page',
            'slug'  => 'draft-page-' . bin2hex(random_bytes(3)),
        ]);

        $this->login($actor, 'editor', [
            'posts.list', 'posts.edit', 'posts.publish',
            'pages.list', 'pages.edit',
        ]);

        $response = $this->send('PUT', '/admin/posts/' . $pageId, [
            'title'    => 'Now Published',
            'slug'     => (string) $this->db->fetchOne('SELECT slug FROM ' . VL_DB_PREFIX . 'posts WHERE id = ?', [$pageId]),
            'body'     => '<p>Body</p>',
            'status'   => 'published',
            'language' => 'en',
        ], $this->csrfHeaders());

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM ' . VL_DB_PREFIX . 'posts WHERE id = ?', [$pageId]));
    }

    public function testPageRevisionEndpointRejectsPostId(): void
    {
        $author = $this->createUser('editor');
        $postId = $this->insertPost('post', 'published', $author, ['body' => 'TOP-SECRET-BODY']);
        $revId  = $this->insertRevision($postId, $author, 'Old', 'TOP-SECRET-REVISION');

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['pages.list', 'pages.edit']);

        $response = $this->send('GET', '/admin/pages/' . $postId . '/revisions/' . $revId);
        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('TOP-SECRET-REVISION', (string) $response->getBody());
    }

    public function testRevisionDetailRequiresEditPermissionOnPost(): void
    {
        $author = $this->createUser('author');
        $postId = $this->insertPost('post', 'published', $author, ['body' => 'BODY']);
        $revId  = $this->insertRevision($postId, $author, 'Old', 'SECRET-REVISION-BODY');

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list', 'cpt.portfolio.edit']);

        $response = $this->send('GET', '/admin/posts/' . $postId . '/revisions/' . $revId);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('SECRET-REVISION-BODY', (string) $response->getBody());
    }

    public function testRevisionsJsonRequiresEditPermissionOnPost(): void
    {
        $author = $this->createUser('author');
        $postId = $this->insertPost('post', 'published', $author);
        $this->insertRevision($postId, $author, 'CONFIDENTIAL-TITLE');

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list', 'cpt.portfolio.edit']);

        $response = $this->send('GET', '/admin/posts/' . $postId . '/revisions/json');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('CONFIDENTIAL-TITLE', (string) $response->getBody());
    }

    public function testRevisionDiffRequiresEditPermissionOnPost(): void
    {
        $author = $this->createUser('author');
        $postId = $this->insertPost('post', 'published', $author, ['body' => 'New body']);
        $revId  = $this->insertRevision($postId, $author, 'Old', 'CONFIDENTIAL-DIFF');

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list', 'cpt.portfolio.edit']);

        $response = $this->send('GET', '/admin/posts/' . $postId . '/revisions/' . $revId . '/diff/current');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringNotContainsString('CONFIDENTIAL-DIFF', (string) $response->getBody());
    }

    public function testDeleteRevisionRequiresDeletePermissionOnPost(): void
    {
        $author = $this->createUser('author');
        $postId = $this->insertPost('post', 'published', $author);
        $revId  = $this->insertRevision($postId, $author);

        $actor = $this->createUser('editor');
        $this->login($actor, 'editor', ['cpt.portfolio.list', 'cpt.portfolio.delete']);

        $response = $this->send('POST', '/admin/posts/' . $postId . '/revisions/' . $revId . '/delete', [], $this->csrfHeaders());
        self::assertSame(403, $response->getStatusCode());
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM ' . VL_DB_PREFIX . 'revisions WHERE id = ?', [$revId]));
    }
}

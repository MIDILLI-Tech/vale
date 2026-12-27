<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class FormSecurityTest extends AdminContentTestCase
{
    public function testDestroySubmissionFromAnotherFormIsRejected(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $formA = $this->insertForm('Form A', 'form-a-' . bin2hex(random_bytes(3)));
        $formB = $this->insertForm('Form B', 'form-b-' . bin2hex(random_bytes(3)));
        $subB  = $this->insertSubmission($formB, 'victim@example.com');

        $response = $this->send('DELETE', '/admin/forms/' . $formA . '/submissions/' . $subB, null, $this->csrfHeaders());

        self::assertSame(404, $response->getStatusCode());
        self::assertNotFalse($this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'form_submissions WHERE id = ?',
            [$subB]
        ));
    }

    public function testBulkSubmissionsDoesNotRedirectToExternalReferer(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $form = $this->insertForm('Form', 'form-ref-' . bin2hex(random_bytes(3)));
        $sub  = $this->insertSubmission($form);

        $response = $this->send('POST', '/admin/bulk/submissions', [
            'ids'    => json_encode([$sub]),
            'action' => 'mark-read',
        ], $this->csrfHeaders() + ['Referer' => 'https://evil.example/submissions']);

        self::assertSame(302, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringNotContainsString('evil.example', $location);
        self::assertStringStartsWith(admin_url(), $location);
    }

    public function testModerateCommentDoesNotRedirectToExternalReferer(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $this->db->insert(VL_DB_PREFIX . 'comments', [
            'entity_type'  => 'post',
            'entity_id'    => 1,
            'author_name'  => 'Commenter',
            'author_email' => 'commenter@example.com',
            'body'         => 'Hello',
            'status'       => 'pending',
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
        $commentId = (int) $this->db->lastInsertId();

        $response = $this->send('POST', '/admin/comments/' . $commentId . '/moderate', [
            'action' => 'approve',
        ], $this->csrfHeaders() + ['Referer' => 'https://evil.example/']);

        self::assertSame(302, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringNotContainsString('evil.example', $location);
        self::assertStringStartsWith(admin_url(), $location);
    }

    public function testStoreRejectsTranslationOfAnotherTranslation(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $root = $this->insertForm('Root', 'root-' . bin2hex(random_bytes(3)), 'en');
        $fr   = $this->insertForm('Root FR', 'root-fr-' . bin2hex(random_bytes(3)), 'fr', $root);

        $response = $this->send('POST', '/admin/forms', [
            'name'           => 'Child Of Translation',
            'slug'           => 'child-of-translation-' . bin2hex(random_bytes(3)),
            'language'       => 'de',
            'translation_of' => (string) $fr,
            'fields_json'    => '[]',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        self::assertFalse($this->db->fetchOne(
            'SELECT id FROM ' . VL_DB_PREFIX . 'forms WHERE name = ?',
            ['Child Of Translation']
        ));
    }

    public function testUpdateRejectsSelfAsTranslationOriginal(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $form = $this->insertForm('Selfish', 'selfish-' . bin2hex(random_bytes(3)), 'en');

        $response = $this->send('PUT', '/admin/forms/' . $form, [
            'name'           => 'Selfish',
            'language'       => 'fr',
            'translation_of' => (string) $form,
            'fields_json'    => '[]',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative('SELECT language, translation_of FROM ' . VL_DB_PREFIX . 'forms WHERE id = ?', [$form]);
        self::assertSame('en', $row['language']);
        self::assertNull($row['translation_of']);
    }

    public function testUpdateRejectsTranslationOfChildForm(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $root  = $this->insertForm('Root Two', 'root-two-' . bin2hex(random_bytes(3)), 'en');
        $child = $this->insertForm('Root Two FR', 'root-two-fr-' . bin2hex(random_bytes(3)), 'fr', $root);
        $other = $this->insertForm('Other', 'other-' . bin2hex(random_bytes(3)), 'en');

        $response = $this->send('PUT', '/admin/forms/' . $other, [
            'name'           => 'Other',
            'language'       => 'de',
            'translation_of' => (string) $child,
            'fields_json'    => '[]',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative('SELECT language, translation_of FROM ' . VL_DB_PREFIX . 'forms WHERE id = ?', [$other]);
        self::assertSame('en', $row['language']);
        self::assertNull($row['translation_of']);
    }

    public function testUpdateChangingLanguageCannotDuplicateTranslationLanguage(): void
    {
        $actor = $this->createUser('super_admin');
        $this->login($actor, 'super_admin', []);

        $root = $this->insertForm('Lang Root', 'lang-root-' . bin2hex(random_bytes(3)), 'en');
        $fr   = $this->insertForm('Lang Root FR', 'lang-root-fr-' . bin2hex(random_bytes(3)), 'fr', $root);

        $response = $this->send('PUT', '/admin/forms/' . $fr, [
            'name'        => 'Lang Root FR',
            'language'    => 'en',
            'fields_json' => '[]',
        ], $this->csrfHeaders());

        self::assertSame(302, $response->getStatusCode());
        $row = $this->db->fetchAssociative('SELECT language, translation_of FROM ' . VL_DB_PREFIX . 'forms WHERE id = ?', [$fr]);
        self::assertSame('fr', $row['language']);
        self::assertSame($root, (int) $row['translation_of']);
    }
}

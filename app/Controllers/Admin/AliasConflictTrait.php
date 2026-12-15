<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Admin;

trait AliasConflictTrait
{
    /**
     * Alias chip conflict metadata for the edit screen: leaf => tooltip + edit URL.
     *
     * @return array<string, array{tooltip: string, url: string}>
     */
    private function aliasChipConflicts(string $canonical, string $basePath): array
    {
        if ($this->aliasResolver === null) {
            return [];
        }

        $conflicts = [];
        foreach ($this->aliasResolver->chipConflicts($canonical, $basePath) as $item) {
            $conflicts[$item['leaf']] = [
                'tooltip' => $this->translator->get(
                    'This alias is currently used by :kind ":title".',
                    [':kind' => $this->aliasOwnerLabel($item), ':title' => $item['title']]
                ),
                'url' => admin_url($item['edit_path']),
            ];
        }

        return $conflicts;
    }

    /**
     * Flash a warning when the just-saved slug is already an alias of another entry.
     */
    private function flashAliasShadowWarning(string $canonical): void
    {
        if ($this->aliasResolver === null) {
            return;
        }

        $parts = [];
        foreach ($this->aliasResolver->shadowedBySaved($canonical) as $item) {
            $title   = htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8');
            $url     = htmlspecialchars(admin_url($item['edit_path']), ENT_QUOTES, 'UTF-8');
            $parts[] = $this->translator->get(
                'The slug ":slug" you used is used as an alias on the :kind ":title". Links to it now show this content; the alias no longer works.',
                [
                    ':slug'  => $item['leaf'],
                    ':kind'  => $this->aliasOwnerLabel($item),
                    ':title' => '<a href="' . $url . '" class="underline font-medium">' . $title . '</a>',
                ]
            );
        }

        if ($parts === []) {
            return;
        }

        $message  = implode('<br>', $parts);
        $existing = $this->session->get('flash_warning');
        $this->session->set(
            'flash_warning',
            is_string($existing) && $existing !== '' ? $existing . '<br>' . $message : $message
        );
    }

    /** @param array{kind: string, title: string, type_name?: string} $item */
    private function aliasOwnerLabel(array $item): string
    {
        return match ($item['kind']) {
            'page'    => $this->translator->get('Page'),
            'post'    => $this->translator->get('Post'),
            'product' => $this->translator->get('Product'),
            default   => $item['type_name'] ?? $this->translator->get('Post'),
        };
    }
}

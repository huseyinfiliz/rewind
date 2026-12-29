<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Template;

use Carbon\Carbon;
use Flarum\Foundation\Paths;
use HuseyinFiliz\Rewind\Event\TemplateChanged;
use HuseyinFiliz\Rewind\Template\Exception\InvalidTemplateException;
use HuseyinFiliz\Rewind\Template\Exception\TemplateAlreadyExistsException;
use HuseyinFiliz\Rewind\Template\Exception\TemplateNotFoundException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Filesystem\Filesystem;

class RewindTemplateManager
{
    public const ALLOWED_TYPES = ['user', 'community', 'error'];

    protected string $storageViewsPath;
    protected string $builtinViewsPath;
    protected Filesystem $files;

    public function __construct(
        protected Paths $paths,
        protected ?ViewFactory $viewFactory = null,
        protected ?Dispatcher $events = null,
        ?Filesystem $files = null,
    ) {
        $this->storageViewsPath = rtrim($this->paths->storage, '/\\').'/rewind/views';
        $this->builtinViewsPath = dirname(__DIR__, 2).'/resources/views';
        $this->files = $files ?? new Filesystem();
    }

    public function getStorageViewsPath(): string
    {
        return $this->storageViewsPath;
    }

    public function getBuiltinViewsPath(): string
    {
        return $this->builtinViewsPath;
    }

    /**
     * @throws InvalidTemplateException
     */
    public function buildId(string $type, ?int $year = null): string
    {
        $type = strtolower(trim($type));

        if (! in_array($type, self::ALLOWED_TYPES, true)) {
            throw new InvalidTemplateException("Invalid template type '{$type}'. Allowed types: ".implode(', ', self::ALLOWED_TYPES));
        }

        if ($type === 'error') {
            if ($year !== null && $year !== 0) {
                throw new InvalidTemplateException('The error template cannot be year-specific.');
            }

            return 'error';
        }

        if ($year !== null && $year !== 0) {
            if ($year < 2000 || $year > 2100) {
                throw new InvalidTemplateException('Year must be a whole number between 2000 and 2100.');
            }

            return "{$type}_{$year}";
        }

        return $type;
    }

    /**
     * Parse and validate template ID into metadata.
     *
     * @return array{id: string, type: string, year: ?int, filename: string, title: string, builtinPath: string, customPath: string}|null
     */
    public function parseId(string $id): ?array
    {
        $id = trim($id);

        if ($id === 'error') {
            return [
                'id' => 'error',
                'type' => 'error',
                'year' => null,
                'filename' => 'error.blade.php',
                'title' => 'Error Page (Default)',
                'builtinPath' => $this->builtinViewsPath.'/error.blade.php',
                'customPath' => $this->storageViewsPath.'/error.blade.php',
            ];
        }

        if (preg_match('/^(user|community)(?:_([2-9][0-9]{3}))?$/', $id, $matches)) {
            $type = $matches[1];
            $year = isset($matches[2]) ? (int) $matches[2] : null;

            if ($year !== null && ($year < 2000 || $year > 2100)) {
                return null;
            }

            $typeLabel = ucfirst($type);
            $title = $year ? "{$typeLabel} ({$year})" : "{$typeLabel} (Default Fallback)";
            $filename = "{$id}.blade.php";

            return [
                'id' => $id,
                'type' => $type,
                'year' => $year,
                'filename' => $filename,
                'title' => $title,
                'builtinPath' => $this->builtinViewsPath."/{$type}.blade.php",
                'customPath' => $this->storageViewsPath."/{$filename}",
            ];
        }

        return null;
    }

    /**
     * List all existing custom templates in storage/rewind/views/.
     *
     * @return list<array{id: string, type: string, year: ?int, filename: string, title: string, size: int, modifiedAt: string, isCustom: bool}>
     */
    public function listTemplates(): array
    {
        $this->ensureStorageDirExists();

        if (! $this->files->isDirectory($this->storageViewsPath)) {
            return [];
        }

        try {
            $files = $this->files->files($this->storageViewsPath);
        } catch (\Throwable) {
            return [];
        }

        $templates = [];

        foreach ($files as $file) {
            $filename = $file->getFilename();
            if (! str_ends_with($filename, '.blade.php')) {
                continue;
            }

            $id = substr($filename, 0, -strlen('.blade.php'));
            $parsed = $this->parseId($id);

            if (! $parsed) {
                continue;
            }

            $filePath = $parsed['customPath'];
            if (! $this->files->isFile($filePath)) {
                continue;
            }

            $size = $this->files->size($filePath) ?: 0;
            $mtime = $this->files->lastModified($filePath) ?: time();

            $templates[] = [
                'id' => $parsed['id'],
                'type' => $parsed['type'],
                'year' => $parsed['year'],
                'filename' => $parsed['filename'],
                'title' => $parsed['title'],
                'size' => $size,
                'modifiedAt' => Carbon::createFromTimestamp($mtime)->toIso8601String(),
                'isCustom' => true,
            ];
        }

        // Sort: user first (default, then year desc), community next (default, then year desc), error last
        usort($templates, function (array $a, array $b) {
            $typeOrder = ['user' => 1, 'community' => 2, 'error' => 3];
            $orderA = $typeOrder[$a['type']] ?? 99;
            $orderB = $typeOrder[$b['type']] ?? 99;

            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }

            $yearA = $a['year'] ?? 9999;
            $yearB = $b['year'] ?? 9999;

            return $yearB <=> $yearA;
        });

        return $templates;
    }

    /**
     * @return array{id: string, type: string, year: ?int, filename: string, title: string, size: int, modifiedAt: string, isCustom: bool, content?: string}
     *
     * @throws TemplateNotFoundException
     */
    public function getTemplate(string $id, bool $includeContent = true): array
    {
        $parsed = $this->parseId($id);

        if (! $parsed) {
            throw new TemplateNotFoundException("Template '{$id}' is not a valid template identifier.");
        }

        $filePath = $parsed['customPath'];

        if (! $this->files->isFile($filePath)) {
            throw new TemplateNotFoundException("Custom template '{$id}' does not exist in storage.");
        }

        $size = $this->files->size($filePath) ?: 0;
        $mtime = $this->files->lastModified($filePath) ?: time();

        $data = [
            'id' => $parsed['id'],
            'type' => $parsed['type'],
            'year' => $parsed['year'],
            'filename' => $parsed['filename'],
            'title' => $parsed['title'],
            'size' => $size,
            'modifiedAt' => Carbon::createFromTimestamp($mtime)->toIso8601String(),
            'isCustom' => true,
        ];

        if ($includeContent) {
            try {
                $data['content'] = $this->files->get($filePath);
            } catch (FileNotFoundException) {
                throw new TemplateNotFoundException("Custom template '{$id}' does not exist in storage.");
            }
        }

        return $data;
    }

    /**
     * Create a new custom template by copying the built-in default.
     *
     * @return array{id: string, type: string, year: ?int, filename: string, title: string, size: int, modifiedAt: string, isCustom: bool, content?: string}
     *
     * @throws InvalidTemplateException
     * @throws TemplateAlreadyExistsException
     */
    public function createTemplate(string $type, ?int $year = null): array
    {
        $id = $this->buildId($type, $year);
        $parsed = $this->parseId($id);

        if (! $parsed) {
            throw new InvalidTemplateException("Could not resolve template '{$id}'.");
        }

        $this->ensureStorageDirExists();

        $destPath = $parsed['customPath'];
        if ($this->files->exists($destPath)) {
            throw new TemplateAlreadyExistsException("Template '{$id}' already exists at storage/rewind/views/{$parsed['filename']}.");
        }

        $builtinPath = $parsed['builtinPath'];
        if (! $this->files->exists($builtinPath)) {
            throw new \RuntimeException("Built-in template '{$builtinPath}' not found.");
        }

        try {
            $content = $this->files->get($builtinPath);
        } catch (FileNotFoundException) {
            throw new \RuntimeException("Failed to read built-in template '{$builtinPath}'.");
        }

        if ($this->files->put($destPath, $content, true) === false) {
            throw new \RuntimeException("Failed to write template file to '{$destPath}'.");
        }

        $this->clearCompiledViewCache();

        $template = $this->getTemplate($id, true);
        $this->events?->dispatch(new TemplateChanged($id, 'created'));

        return $template;
    }

    /**
     * Save updated content to an existing custom template.
     *
     * @return array{id: string, type: string, year: ?int, filename: string, title: string, size: int, modifiedAt: string, isCustom: bool, content?: string}
     *
     * @throws TemplateNotFoundException
     * @throws InvalidTemplateException
     * @throws \RuntimeException
     */
    public function updateTemplate(string $id, string $content): array
    {
        $parsed = $this->parseId($id);

        if (! $parsed) {
            throw new TemplateNotFoundException("Template '{$id}' is not a valid template identifier.");
        }

        if (preg_match('/<\?(?:php|=)/i', $content)) {
            throw new InvalidTemplateException('Raw PHP tags are not permitted in template files.');
        }

        $destPath = $parsed['customPath'];
        if (! $this->files->exists($destPath)) {
            throw new TemplateNotFoundException("Custom template '{$id}' does not exist. Create it first before editing.");
        }

        try {
            $changed = $this->files->get($destPath) !== $content;
        } catch (FileNotFoundException) {
            throw new TemplateNotFoundException("Custom template '{$id}' does not exist. Create it first before editing.");
        }

        if ($this->files->put($destPath, $content, true) === false) {
            throw new \RuntimeException("Failed to save template file '{$destPath}'.");
        }

        $this->clearCompiledViewCache();

        $template = $this->getTemplate($id, true);
        if ($changed) {
            $this->events?->dispatch(new TemplateChanged($id, 'updated'));
        }

        return $template;
    }

    /**
     * Delete an existing custom template.
     *
     * @throws TemplateNotFoundException
     */
    public function deleteTemplate(string $id): void
    {
        $parsed = $this->parseId($id);

        if (! $parsed) {
            throw new TemplateNotFoundException("Template '{$id}' is not a valid template identifier.");
        }

        $destPath = $parsed['customPath'];
        if (! $this->files->exists($destPath)) {
            throw new TemplateNotFoundException("Custom template '{$id}' does not exist.");
        }

        if (! $this->files->delete($destPath)) {
            throw new \RuntimeException("Failed to delete template file '{$destPath}'.");
        }

        $this->clearCompiledViewCache();
        $this->events?->dispatch(new TemplateChanged($id, 'deleted'));
    }

    public function ensureStorageDirExists(): void
    {
        if (! $this->files->isDirectory($this->storageViewsPath)) {
            $this->files->makeDirectory($this->storageViewsPath, 0755, true, true);
        }
    }

    /**
     * Clears view finder cache so template location changes are immediately detected.
     */
    public function clearCompiledViewCache(): void
    {
        if ($this->viewFactory instanceof \Illuminate\View\Factory) {
            $this->viewFactory->flushFinderCache();
        }
    }
}

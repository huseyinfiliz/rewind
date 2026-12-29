<?php

/*
 * This file is part of huseyinfiliz/rewind.
 *
 * Copyright (c) 2026 Hüseyin Filiz.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace HuseyinFiliz\Rewind\Http\Controller\Admin;

use Flarum\Http\RequestUtil;
use HuseyinFiliz\Rewind\Template\Exception\InvalidTemplateException;
use HuseyinFiliz\Rewind\Template\Exception\TemplateNotFoundException;
use HuseyinFiliz\Rewind\Template\RewindTemplateManager;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

class UpdateTemplateController implements RequestHandlerInterface
{
    public function __construct(
        protected RewindTemplateManager $templateManager,
        protected LoggerInterface $logger,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $routeParams = (array) $request->getAttribute('routeParameters', []);
        $id = (string) ($routeParams['id'] ?? '');

        $body = $request->getParsedBody();
        if (empty($body)) {
            $raw = (string) $request->getBody();
            $body = json_decode($raw, true) ?: [];
        }

        if (! isset($body['content'])) {
            return new JsonResponse([
                'error' => 'Template content is required.',
            ], 400);
        }

        $content = (string) $body['content'];

        try {
            $template = $this->templateManager->updateTemplate($id, $content);

            return new JsonResponse([
                'template' => $template,
            ]);
        } catch (TemplateNotFoundException $e) {
            return new JsonResponse([
                'error' => $e->getMessage(),
            ], 404);
        } catch (InvalidTemplateException $e) {
            return new JsonResponse([
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update Rewind template.', ['exception' => $e]);

            return new JsonResponse([
                'error' => 'Failed to update template.',
            ], 500);
        }
    }
}

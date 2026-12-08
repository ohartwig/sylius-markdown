<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusMarkdown\EventListener;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Provider\ResponseHeaderContributorInterface;
use Koh\SyliusMarkdown\Negotiation\AcceptParser;
use Koh\SyliusMarkdown\Renderer\MarkdownResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds `Vary: Accept` to the HTML side of a negotiable route.
 *
 * Without it a shared cache stores the HTML variant under a key that ignores
 * Accept and then serves that HTML to the next client asking for Markdown —
 * and vice versa. The Markdown response sets Vary itself; this covers its
 * counterpart.
 *
 * Scoped to routes that actually have a provider. Setting Vary: Accept globally
 * fragments the cache for every page that has no Markdown representation at all.
 *
 * A successful HTML page on such a route also names its Markdown rendition:
 * `Link: <url>; rel="alternate"; type="text/markdown"` (RFC 8288), the
 * discovery hint llms.txt asks for. The rendition is negotiated at the same
 * URL, built from the channel like the Markdown side's canonical link — never
 * from the Host header.
 */
final class VaryAcceptContributor implements ResponseHeaderContributorInterface
{
    public function __construct(private readonly MarkdownResolver $resolver)
    {
    }

    public function supports(Request $request, Response $response): bool
    {
        return str_contains($response->headers->get('Content-Type', ''), 'text/html')
            && $this->resolver->supports($request);
    }

    public function contribute(Request $request, Response $response, AgentContext $context): void
    {
        // Merge, never replace: Sylius varies on other headers too.
        $vary = $response->getVary();
        if (!\in_array('Accept', $vary, true)) {
            $vary[] = 'Accept';
            $response->setVary($vary);
        }

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            return;
        }

        $link = \sprintf('<%s>; rel="alternate"; type="%s"', $context->url($request->getPathInfo()), AcceptParser::MARKDOWN);
        if (!\in_array($link, $response->headers->all('link'), true)) {
            // Append, never replace: other contributors add Link headers too.
            $response->headers->set('Link', $link, false);
        }
    }
}

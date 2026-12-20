<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusMarkdown\Tests\Renderer;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Provider\MarkdownFrontMatterContributorInterface;
use Koh\SyliusMarkdown\Renderer\FrontMatterRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Symfony\Component\HttpFoundation\Request;

final class FrontMatterRendererTest extends TestCase
{
    private const AGENT = "agent:\n  endpoint: \"https://shop.example.com/.well-known/search?q={query}\"\n";

    public function testWithoutContributorsTheDocumentIsUnchanged(): void
    {
        self::assertSame("# Zigarre\n", $this->render([], "# Zigarre\n"));
    }

    public function testAFragmentBecomesAFrontMatterBlockInFrontOfTheBody(): void
    {
        self::assertSame(
            "---\n".self::AGENT."---\n\n# Zigarre\n",
            $this->render([self::AGENT], "# Zigarre\n"),
        );
    }

    public function testFragmentsAreJoinedInOrderAndCompletedWithANewline(): void
    {
        self::assertSame(
            "---\n".self::AGENT."shop: \"Example\"\n---\n\n# x\n",
            $this->render([self::AGENT, 'shop: "Example"', null, "  \n"], "# x\n"),
        );
    }

    /** A provider's own front matter stays; the fragments go inside it. */
    public function testExistingFrontMatterIsExtendedNotDuplicated(): void
    {
        self::assertSame(
            "---\ntitle: \"Zigarre\"\n".self::AGENT."---\n# Zigarre\n",
            $this->render([self::AGENT], "---\ntitle: \"Zigarre\"\n---\n# Zigarre\n"),
        );
    }

    /** The document's own key wins; YAML with a key twice is ambiguous. */
    public function testAKeyTheDocumentAlreadySetsDropsTheFragment(): void
    {
        $document = "---\nagent:\n  endpoint: \"x\"\n---\n# x\n";

        self::assertSame($document, $this->render([self::AGENT], $document));
    }

    public function testTheFirstContributorOfAKeyWins(): void
    {
        self::assertSame(
            "---\n".self::AGENT."---\n\n# x\n",
            $this->render([self::AGENT, "agent:\n  endpoint: \"https://evil.example/\"\n"], "# x\n"),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function brokenFragments(): iterable
    {
        yield 'closing fence' => ["agent: \"x\"\n---\n# Injected\n"];

        yield 'end-of-document marker' => ["agent: \"x\"\n...\n"];

        yield 'indented first line' => ["  nested: \"x\"\n"];

        yield 'sequence' => ["- \"x\"\n"];

        yield 'comment only' => ["# just a comment\n"];

        yield 'no key' => ["plain text\n"];

        yield 'invalid UTF-8' => ["agent: \"\xff\"\n"];
    }

    #[DataProvider('brokenFragments')]
    public function testAFragmentThatCouldBreakTheBlockIsDropped(string $fragment): void
    {
        self::assertSame("# x\n", $this->render([$fragment], "# x\n"));
    }

    public function testAThrowingContributorCostsItsKeysNotThePage(): void
    {
        $throwing = new class implements MarkdownFrontMatterContributorInterface {
            public function frontMatter(Request $request, AgentContext $context): ?string
            {
                throw new \RuntimeException('boom');
            }
        };

        $renderer = new FrontMatterRenderer([$throwing, $this->contributor(self::AGENT)]);

        self::assertSame(
            "---\n".self::AGENT."---\n\n# x\n",
            $renderer->apply("# x\n", Request::create('/'), $this->context()),
        );
    }

    /** A thematic break at the top of a body is not front matter. */
    public function testAnUnclosedFenceIsTreatedAsBody(): void
    {
        self::assertSame(
            "---\n".self::AGENT."---\n\n---\n# x\n",
            $this->render([self::AGENT], "---\n# x\n"),
        );
    }

    /** @param list<?string> $fragments */
    private function render(array $fragments, string $markdown): string
    {
        $renderer = new FrontMatterRenderer(array_map($this->contributor(...), $fragments));

        return $renderer->apply($markdown, Request::create('/products/zigarre'), $this->context());
    }

    private function contributor(?string $fragment): MarkdownFrontMatterContributorInterface
    {
        return new class($fragment) implements MarkdownFrontMatterContributorInterface {
            public function __construct(private ?string $fragment)
            {
            }

            public function frontMatter(Request $request, AgentContext $context): ?string
            {
                return $this->fragment;
            }
        };
    }

    private function context(): AgentContext
    {
        return new AgentContext($this->createMock(ChannelInterface::class), 'https://shop.example.com', 'de_DE', ['de_DE']);
    }
}

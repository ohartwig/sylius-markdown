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
use Psr\Log\AbstractLogger;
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

    public function testCarriageReturnsAreNormalised(): void
    {
        self::assertSame(
            "---\nagent:\n  method: \"GET\"\nshop: \"x\"\n---\n\n# x\n",
            $this->render(["agent:\r\n  method: \"GET\"\r\n", "shop: \"x\"\r"], "# x\n"),
        );
    }

    /** A dash or dot run that is not a marker on a line of its own is data. */
    public function testMarkerLikeTextThatIsNoMarkerIsKept(): void
    {
        $fragment = "agent: \"a --- b\"\n...more: \"c\"\nplain: rule ---\n";

        self::assertSame("---\n".$fragment."---\n\n# x\n", $this->render([$fragment], "# x\n"));
    }

    /** A thematic break further down the body is not front matter. */
    public function testFencesBelowTheFirstLineAreBody(): void
    {
        $body = "# Title\n---\nnot: \"front matter\"\n---\n";

        self::assertSame("---\n".self::AGENT."---\n\n".$body, $this->render([self::AGENT], $body));
    }

    public function testAnEmptyExistingBlockIsFilled(): void
    {
        self::assertSame("---\n".self::AGENT."---\n# x\n", $this->render([self::AGENT], "---\n---\n# x\n"));
    }

    /** Dropping one fragment must not stop the ones after it, nor forget the keys before it. */
    public function testAClashDropsOnlyThatFragment(): void
    {
        $shop = "shop: \"Example\"\n";
        $late = "late: \"yes\"\n";

        self::assertSame(
            "---\n".self::AGENT.$shop.$late."---\n\n# x\n",
            $this->render([self::AGENT, $shop, "agent: \"again\"\n", $late, "shop: \"again\"\n"], "# x\n"),
        );
    }

    public function testQuotedKeysClashWithPlainOnes(): void
    {
        self::assertSame(
            "---\n".self::AGENT."---\n\n# x\n",
            $this->render([self::AGENT, "\"agent\": \"x\"\n", "'agent': \"y\"\n"], "# x\n"),
        );
    }

    public function testTopLevelKeysAreTheUnquotedColumnZeroKeys(): void
    {
        self::assertSame(
            ['agent', 'shop', 'quoted', 'single'],
            FrontMatterRenderer::topLevelKeys("agent:\n  endpoint: \"x\"\nshop: \"y\"\n# c: 1\n- item: 2\n\"quoted\": 3\n'single': 4\nurl:x\n"),
        );
    }

    public function testEveryDroppedFragmentIsLoggedWithItsContributor(): void
    {
        $logger = new RecordingLogger();
        $throwing = new class implements MarkdownFrontMatterContributorInterface {
            public function frontMatter(Request $request, AgentContext $context): ?string
            {
                throw new \RuntimeException('boom');
            }
        };
        $first = $this->contributor(self::AGENT);
        $clashing = $this->contributor("agent: \"x\"\nshop: \"y\"\n");
        $broken = $this->contributor("- \"x\"\n");

        (new FrontMatterRenderer([$throwing, $first, $clashing, $broken, $this->contributor(" \n"), $this->contributor(null)], $logger))
            ->apply("# x\n", Request::create('/'), $this->context());

        self::assertCount(3, $logger->records);
        [$error, $clash, $invalid] = $logger->records;

        self::assertSame('error', $error[0]);
        self::assertSame($throwing::class, $error[2]['contributor']);
        self::assertInstanceOf(\RuntimeException::class, $error[2]['exception']);

        self::assertSame('warning', $clash[0]);
        self::assertStringContainsString('already set', $clash[1]);
        self::assertSame(['contributor' => $clashing::class, 'key' => 'agent'], $clash[2]);

        self::assertSame('warning', $invalid[0]);
        self::assertSame(['contributor' => $broken::class], $invalid[2]);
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

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{mixed, string, array<mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}

<?php

declare(strict_types=1);

/*
 * This file is part of the ProductQuestion module for Thelia 3.
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ProductQuestion\Tests\Integration\BackOffice;

use ProductQuestion\Model\Map\ProductQuestionTableMap;
use ProductQuestion\Model\ProductQuestion;
use ProductQuestion\Model\ProductQuestionAnswer;
use ProductQuestion\Model\ProductQuestionQuery;
use ProductQuestion\Model\ProductQuestionStatus;
use ProductQuestion\Service\BackOffice\PendingModerationCount;
use ProductQuestion\Tests\Double\AdminSessionInjector;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Customer;
use Thelia\Model\SalesRepPortfolio;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * A sales representative (Thelia 3.5) moderates the questions of the customers of their portfolio and
 * those nobody owns: the question of another customer answers as one that does not exist.
 */
final class PortfolioModerationTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/module/ProductQuestion';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private ProductQuestion $mine;

    private ProductQuestion $ownerless;

    private ProductQuestion $other;

    private Customer $otherCustomer;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(PortfolioResolver::class)) {
            self::markTestSkipped('Sales representative portfolios need Thelia 3.5.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->otherCustomer = $this->factory->customer($this->factory->customerTitle());

        $this->mine = $this->question((int) $product->getId(), (int) $customer->getId(), 'Question of my customer?');
        $this->ownerless = $this->question((int) $product->getId(), null, 'Question nobody owns?');
        $this->other = $this->question((int) $product->getId(), (int) $this->otherCustomer->getId(), 'Question of another customer?');

        $representative = $this->factory->admin();
        $representative->setIsSalesRep(1)->save();
        (new SalesRepPortfolio())->setAdminId($representative->getId())->setCustomerId($customer->getId())->save();
        $representative->eraseCredentials();
        $this->injector->setAdmin($representative);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->injector->setAdmin(null);
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
        }

        parent::tearDown();
    }

    public function testTheListAndItsCountLeaveOutTheQuestionsOfOtherCustomers(): void
    {
        $this->client->request('GET', self::LIST_URL);
        $page = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Question of my customer?', $page);
        self::assertStringContainsString('Question nobody owns?', $page);
        self::assertStringNotContainsString('Question of another customer?', $page);
    }

    public function testTheMenuCountLeavesOutTheSameQuestions(): void
    {
        (new ProductQuestionAnswer())->setQuestionId($this->other->getId())->setContent('Pending answer')->setStatus(ProductQuestionStatus::Pending->value)->save();
        $pendingOfAll = $this->getService(PendingModerationCount::class)->total();

        $crawler = $this->client->request('GET', self::LIST_URL);
        $badge = (int) $crawler->filter('[data-testid="bo-nav-product-question-pending"]')->text();

        // The other question and its answer are not counted for the representative.
        self::assertSame($pendingOfAll - 2, $badge);
    }

    public function testTheQuestionOfAnotherCustomerIsNotFound(): void
    {
        // Read first: the screen of one's own question carries the session token.
        $token = $this->token();

        $this->client->request('GET', self::LIST_URL.'/'.$this->other->getId());
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        foreach (['publish', 'refuse', 'delete'] as $decision) {
            $this->client->request('POST', self::LIST_URL.'/'.$this->other->getId().'/'.$decision, ['_token' => $token]);

            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $decision);
        }

        self::assertSame(ProductQuestionStatus::Pending->value, $this->stored($this->other)?->getStatus());
    }

    public function testABulkDecisionIgnoresTheQuestionOfAnotherCustomer(): void
    {
        $this->client->request('POST', self::LIST_URL.'/bulk', [
            '_token' => $this->token(),
            'decision' => 'delete',
            'ids' => [$this->mine->getId(), $this->ownerless->getId(), $this->other->getId()],
        ]);

        self::assertNull($this->stored($this->mine));
        self::assertNull($this->stored($this->ownerless));
        self::assertNotNull($this->stored($this->other));
    }

    private function question(int $productId, ?int $customerId, string $content): ProductQuestion
    {
        $question = (new ProductQuestion())
            ->setProductId($productId)
            ->setCustomerId($customerId)
            ->setLocale('en_US')
            ->setContent($content)
            ->setStatusEnum(ProductQuestionStatus::Pending);
        $question->save();

        return $question;
    }

    private function token(): string
    {
        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$this->mine->getId());

        return (string) $crawler->filter('[data-testid="product-question-refuse"]')->closest('form')->filter('input[name="_token"]')->attr('value');
    }

    private function stored(ProductQuestion $question): ?ProductQuestion
    {
        ProductQuestionTableMap::clearInstancePool();

        return ProductQuestionQuery::create()->findPk($question->getId());
    }
}

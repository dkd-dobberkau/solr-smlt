<?php

declare(strict_types=1);

namespace Dkd\SolrSemanticMlt\Service;

use ApacheSolrForTypo3\Solr\ConnectionManager;
use ApacheSolrForTypo3\Solr\Domain\Site\SiteHashService;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;

class SmltService
{
    public function __construct(
        private readonly ConnectionManager $connectionManager,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly ClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly SiteHashService $siteHashService,
        private readonly Context $context,
    ) {}

    /**
     * Find documents similar to the given document ID using the SMLT Solr handler.
     *
     * @return array{sourceId: string, mode: string, numFound: int, docs: array<int, array<string, mixed>>}
     */
    public function findSimilar(
        string $documentId,
        Site $site,
        int $languageId = 0,
        int $count = 5,
        string $mode = 'hybrid',
        float $vectorWeight = 0.7,
        float $mltWeight = 0.3,
    ): array {
        try {
            $connection = $this->connectionManager
                ->getConnectionByRootPageId($site->getRootPageId(), $languageId);

            $endpoint = $connection->getEndpoint('read');
            $baseUri = rtrim((string)$endpoint->getCoreBaseUri(), '/');

            $params = http_build_query([
                'smlt' => 'true',
                'smlt.id' => $documentId,
                'smlt.count' => $count,
                'smlt.mode' => $mode,
                'smlt.vectorWeight' => $vectorWeight,
                'smlt.mltWeight' => $mltWeight,
                // only the fields the template shows, no full text
                'smlt.fl' => 'id,title,url',
                'q' => '*:*',
                'rows' => 0,
                'wt' => 'json',
            ]);

            // Solr expects one fq parameter per filter, http_build_query() would write fq[0], fq[1]
            foreach ($this->buildFilterQueries($site) as $filterQuery) {
                $params .= '&fq=' . rawurlencode($filterQuery);
            }
            $url = $baseUri . '/smlt?' . $params;
            $request = $this->requestFactory->createRequest('GET', $url);

            $authentication = $endpoint->getAuthentication();
            if ($authentication !== null && isset($authentication['username'], $authentication['password'])) {
                $credentials = base64_encode($authentication['username'] . ':' . $authentication['password']);
                $request = $request->withHeader('Authorization', 'Basic ' . $credentials);
            }

            $response = $this->httpClient->sendRequest($request);

            if ($response->getStatusCode() !== 200) {
                $this->logger->warning('SMLT request returned HTTP {status}', [
                    'status' => $response->getStatusCode(),
                    'documentId' => $documentId,
                ]);
                return $this->emptyResponse($documentId, $mode);
            }

            $body = json_decode((string)$response->getBody(), true);
            if (!is_array($body) || !isset($body['semanticMoreLikeThis'])) {
                return $this->emptyResponse($documentId, $mode);
            }

            return $body['semanticMoreLikeThis'];
        } catch (ClientExceptionInterface $e) {
            $this->logger->error('SMLT request failed: {message}', [
                'message' => $e->getMessage(),
                'documentId' => $documentId,
                'exception' => $e,
            ]);
            return $this->emptyResponse($documentId, $mode);
        }
    }

    /**
     * @return array{sourceId: string, mode: string, numFound: int, docs: list<never>}
     */
    /**
     * The same filters as the EXT:solr search applies: only documents of the current
     * site that the current frontend user may access.
     *
     * @return list<string>
     */
    private function buildFilterQueries(Site $site): array
    {
        $groups = array_map('intval', (array)$this->context->getPropertyFromAspect('frontend.user', 'groupIds', [0, -1]));
        $groups[] = 0; // public documents
        $groups = array_unique($groups);
        sort($groups, SORT_NUMERIC);

        return [
            '{!typo3access}' . implode(',', $groups),
            'siteHash:"' . $this->siteHashService->getSiteHash($site) . '"',
        ];
    }

    private function emptyResponse(string $documentId, string $mode): array
    {
        return [
            'sourceId' => $documentId,
            'mode' => $mode,
            'numFound' => 0,
            'docs' => [],
        ];
    }
}

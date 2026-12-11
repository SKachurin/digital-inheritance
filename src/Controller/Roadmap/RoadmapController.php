<?php

declare(strict_types=1);

namespace App\Controller\Roadmap;

use App\Service\Roadmap\RoadmapProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

final class RoadmapController extends AbstractController
{
    private const COOKIE_NAME = 'roadmap_voted';
    private const SESSION_KEY = 'roadmap_voted_at';
    private const COOKIE_TTL = 365 * 24 * 60 * 60;

    public function __construct(
        private readonly RoadmapProvider $roadmap,
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
    ) {}

    public function home(Request $request, string $_locale): Response
    {
        try {
            $roadmap = $this->roadmap->getRoadmap($_locale);
        } catch (\Exception $exception) {
            $this->logger->error('Cannot load roadmap.', ['exception' => $exception]);
            $roadmap = null;
        }
        $response = $this->render('home_new.html.twig', [
            'roadmap' => $roadmap,
            'roadmap_locale' => $_locale,
            'roadmap_voted' => $this->hasVoted($request),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    public function vote(Request $request, string $_locale): JsonResponse
    {
        if (!$this->isCsrfTokenValid('roadmap_vote', (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->result(['error' => 'invalid_csrf'], 403);
        }
        try {
            if ($this->hasVoted($request)) {
                return $this->result(['voted' => true, 'totals' => $this->roadmap->getTotals()], 409);
            }
            try {
                $data = $request->toArray();
            } catch (\Exception) {
                return $this->result(['error' => 'invalid_payload'], 400);
            }
            if (!is_string($data['feature_id'] ?? null)) {
                return $this->result(['error' => 'invalid_feature'], 400);
            }
            $totals = $this->roadmap->vote($_locale, $data['feature_id']);
        } catch (\InvalidArgumentException) {
            return $this->result(['error' => 'invalid_feature'], 400);
        } catch (\Exception $exception) {
            $this->logger->error('Cannot save roadmap vote.', ['exception' => $exception]);
            return $this->result(['error' => 'vote_unavailable'], 503);
        }
        // Additional protection against overlapping requests from the same session.
        $request->getSession()->set(self::SESSION_KEY, time());
        $response = $this->result(['voted' => true, 'totals' => $totals]);
        $response->headers->setCookie(Cookie::create(self::COOKIE_NAME)
            ->withValue('yes')
            ->withExpires(time() + self::COOKIE_TTL)
            ->withPath('/')
            ->withSecure($this->kernel->getEnvironment() === 'prod' || $request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));
        return $response;
    }

    private function hasVoted(Request $request): bool
    {
        return $request->cookies->get(self::COOKIE_NAME) === 'yes'
            || (int) $request->getSession()->get(self::SESSION_KEY, 0) > time() - self::COOKIE_TTL;
    }

    private function result(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
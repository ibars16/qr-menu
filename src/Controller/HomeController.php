<?php

namespace App\Controller;

use App\Entity\User;
use App\Security\PanelRoute;
use App\Service\PublicSiteLocaleResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(Request $request, PublicSiteLocaleResolver $localeResolver): Response
    {
        // Logged in: straight to their own panel, in the same order as the
        // login (PanelRoute). Only this exact page: the legal pages, About
        // and /r/{slug} stay reachable logged in. While "Entrando como",
        // getUser() is the restaurant's owner, so the restaurant panel.
        $user = $this->getUser();
        if ($user instanceof User) {
            return $this->redirectToRoute(PanelRoute::for($user));
        }

        $locale = $localeResolver->resolveFromRequest($request);

        return $localeResolver->remember($request, $this->render('home/index.html.twig', [
            'locale'  => $locale,
            'locales' => $localeResolver->getLocales(),
        ]));
    }
}

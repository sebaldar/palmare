<?php

declare(strict_types=1);

namespace App\Controller;

use App\Auth\AuthRepository;
use App\Auth\SessionManager;
use App\Exception\InvalidCredentialsException;
use App\Exception\UnauthorizedException;
use App\Exception\ValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Logging\Logger;
use App\Validation\LoginRequestValidator;

final class AuthController
{
    /**
     * Hash bcrypt di una stringa casuale, che nessuna password può
     * soddisfare: serve solo a far pagare il costo di password_verify()
     * anche quando l'email non esiste (vedi login()).
     *
     * NON È UN SEGRETO, benché i rilevatori automatici lo segnalino — è
     * successo con GitGuardian il 30 agosto 2026, alla prima pubblicazione del
     * repository. La segnalazione è legittima: un hash bcrypt assegnato a una
     * costante che si chiama "PASSWORD" è, quasi sempre, una credenziale
     * sfuggita. Qui no, per tre ragioni:
     *
     *   - bcrypt non è reversibile: dall'hash non si ricava la stringa;
     *   - quella stringa non è la password di nessun account, non è
     *     memorizzata in "users" e non apre niente;
     *   - verificato: non corrisponde ad alcuna password in uso.
     *
     * Va marcato come falso positivo nello strumento, non rimosso: toglierlo
     * significherebbe rinunciare all'equalizzazione dei tempi e rendere di
     * nuovo enumerabili gli account (vedi il commento in login(), con la
     * misura: 1,8 ms contro 44 ms).
     */
    private const DUMMY_PASSWORD_HASH = '$2y$10$XnHkc3Nd3vPuZq5ZH73pZuHbBHgdo8EGU4yo2Qr1vPoGgqaPH/zXq';

    public function __construct(
        private readonly AuthRepository $repository,
        private readonly SessionManager $session,
        private readonly Logger $logger,
        private readonly LoginRequestValidator $validator = new LoginRequestValidator(),
    ) {
    }

    public function login(Request $request): Response
    {
        try {
            $input = $this->validator->validate($request);
        } catch (ValidationException) {
            return Response::invalidInput();
        }

        try {
            $user = $this->repository->findActiveByEmail($input['email']);
        } catch (InvalidCredentialsException) {
            // Pareggia il tempo di risposta con il ramo "utente esistente".
            // Senza questo confronto fittizio il costo del bcrypt viene
            // pagato solo per le email registrate: la risposta è ~25 volte
            // più rapida per quelle inesistenti (misurato: 1,8 ms contro
            // 44 ms) e gli account restano enumerabili a dispetto del
            // messaggio d'errore identico.
            password_verify($input['password'], self::DUMMY_PASSWORD_HASH);
            $this->logger->warning('Login fallito: utente inesistente o disattivato', [
                'email' => $input['email'],
                'ip' => $request->clientIp(),
            ]);

            return Response::invalidCredentials();
        }

        if (!password_verify($input['password'], $user['password_hash'])) {
            $this->logger->warning('Login fallito: password errata', [
                'email' => $user['email'],
                'ip' => $request->clientIp(),
            ]);

            return Response::invalidCredentials();
        }

        $this->session->login($user);
        $this->repository->touchLastLogin($user['id']);
        $this->logger->info('Login riuscito', [
            'email' => $user['email'],
            'ip' => $request->clientIp(),
        ]);

        return Response::authOk(['email' => $user['email'], 'nome' => $user['nome']]);
    }

    public function logout(): Response
    {
        try {
            $this->logger->info('Logout', ['email' => $this->session->requireUser()['email']]);
        } catch (UnauthorizedException) {
            // Sessione già scaduta o assente: niente da tracciare.
        }

        $this->session->logout();

        return Response::ok();
    }

    public function me(): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        return Response::authOk(['email' => $user['email'], 'nome' => $user['nome']]);
    }
}

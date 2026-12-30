<?php
namespace App\Controller;

/**
 * @author Henrik Gebauer <mensa@henrik-gebauer.de>
 * @license https://creativecommons.org/publicdomain/zero/1.0/ CC0 1.0
 */

use App\Model\Enum\UserAgreementAction;
use App\Model\User;
use App\Model\UserAgreement;
use App\Repository\AgreementRepository;
use App\Repository\GroupRepository;
use App\Repository\UserAgreementRepository;
use App\Repository\UserRepository;
use App\Service\CurrentUser;
use App\Service\EmailService;
use App\Service\Ldap;
use Hengeb\Router\Attribute\AllowIf;
use Hengeb\Router\Attribute\PublicAccess;
use Hengeb\Router\Attribute\Route;
use Hengeb\Router\Exception\InvalidUserDataException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aufnahme neuer Mitglieder
 */
class AufnahmeController extends Controller
{
    /** Version des Aufnahmeformulars, die das Aufnahmetool liefern muss */
    const FORM_VERSION = 2;

    /* Felder, die das Aufnahmetool unter den Namen der Datenbankspalten liefert.
       Dazu kommen alle User::AUFGABEN, geburtstag, user_email und die Angaben zu Kenntnisnahme und Einwilligung. */
    const FIELDS = [
        'titel', 'vorname', 'nachname', 'mensa_nr',
        'strasse', 'adresszusatz', 'plz', 'ort', 'land',
        'strasse2', 'adresszusatz2', 'plz2', 'ort2', 'land2',
        'telefon', 'homepage', 'sprachen', 'hobbys',
        'studium_ausbildung', 'ausbildungsstaette', 'abschluss', 'ehrenamt', 'stipendien', 'auslandsaufenthalte',
        'praktika', 'beruf', 'fruehere_taetigkeiten', 'mentoring', 'engagement_ideen',
    ];

    private string $token = '';
    private array $data = [];

    private string $username = '';
    private string $password = '';

    private bool $readyToSave = true;

    public function __construct(
        private EmailService $emailService,
        private Ldap $ldap,
        private UserRepository $userRepository,
        private GroupRepository $groupRepository,
        private AgreementRepository $agreementRepository,
        private UserAgreementRepository $userAgreementRepository,
    ) {}

    #[Route('GET /aufnahme?token={token}'), PublicAccess]
    public function show(string $token): Response
    {
        $this->prepare($token);
        return $this->showForm();
    }

    #[Route('POST /aufnahme?token={token}'), PublicAccess]
    public function submit(string $token): Response {
        $this->prepare($token);
        $this->checkEnteredUsername();
        $this->checkEnteredPassword();

        if ($this->readyToSave) {
            $this->save();
            return $this->redirect('/user/self/edit');
        }
        return $this->showForm();
    }

    private  function prepare(string $token): void
    {
        $this->token = $token;
        $this->setTemplateVariable('token', $this->token);

        $this->requestData();
        $this->checkEmailUsed();
    }

    private function requestData(): void
    {
        $curl = curl_init('http://aufnahme:8080/onboarding/?token=' . $this->token);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($curl);

        if ($response === false) {
            error_log('curl_exec: ' . curl_error($curl));
        }

        $data = curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 ? json_decode($response, associative: true) : null;
        $this->data = $data ?? throw new InvalidUserDataException('Der Link ist ungültig. Wurde der Zugang schon aktiviert?');

        if (($this->data['formVersion'] ?? null) !== self::FORM_VERSION) {
            throw new InvalidUserDataException('Dein Aufnahmeantrag liegt in einem Format vor, das nicht übernommen werden kann. Bitte wende dich an die Mitgliederbetreuung.');
        }
    }

    private function isEmailUsed(): bool
    {
        return ($this->userRepository->getIdByEmail($this->data['user_email']) !== null);
    }

    private function checkEmailUsed(): void
    {
        $this->setTemplateVariable('email', $this->data['user_email']);
        if ($this->isEmailUsed()) {
            $this->readyToSave = false;
            $this->setTemplateVariable('emailUsed', true);
        }
    }

    private function suggestUsername(): string
    {
        // neuen Benutzernamen als Vorschlag generieren
        $username0 = mb_strtolower(trim($this->data['vorname']) . '.' . trim($this->data['nachname']));
        $username0 = strtr($username0, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
            'é' => 'e',
            'ç' => 'c',
            'ǧ' => 'g',
            "'" => '-',
        ]);
        $username0 = preg_replace('/[^a-z0-9_.-]/u', '.', $username0);
        // Eine angehängte Zahl kann einen ungültigen Anfang nicht korrigieren.
        $username0 = preg_replace('/^[^a-z]+/', '', $username0) ?: 'mitglied';
        $username = substr($username0, 0, 255);

        for ($n = 1; !$this->userRepository->isUsernameAvailable($username); ++$n) {
            $username = substr($username0, 0, 255 - strlen((string) $n)) . $n;
        }

        return $username;
    }

    private function checkEnteredUsername(): void
    {
        $this->username = $this->validatePayload(['username' => 'required string'])['username'];

        if (!($this->username)) {
            $this->readyToSave = false;
            $this->setTemplateVariable('usernameMissing', true);
            return;
        }

        if (!User::isUsernameAllowed($this->username)) {
            $this->readyToSave = false;
            $this->setTemplateVariable('usernameInvalid', true);
            return;
        }

        if (!$this->userRepository->isUsernameAvailable($this->username)) {
            $this->readyToSave = false;
            $this->setTemplateVariable('usernameUsed', true);
            return;
        }
    }

    private function checkEnteredPassword(): void
    {
        $input = $this->validatePayload([
            'password' => 'required string untrimmed',
            'password2' => 'required string untrimmed',
        ]);

        $this->password = $input['password'];

        if (!($this->password)) {
            $this->readyToSave = false;
            $this->setTemplateVariable('passwordMissing', true);
            return;
        }

        if ($this->password !== $input['password2']) {
            $this->readyToSave = false;
            $this->setTemplateVariable('passwordMismatch', true);
            return;
        }
    }

    #[Route('GET /aufnahme/test'), AllowIf(productionMode: false)]
    public function testForm(CurrentUser $currentUser): Response
    {
        return $this->render('AufnahmeController/form', ['vorname' => 'Max', 'username' => 'max.mustermann']);
    }

    private function showForm(): Response
    {
        $data = User::getDefaults();
        foreach ($data as $key => $value) {
            if (is_bool($value)) {
                $data[$key] = !!($_POST[$key] ?? $value);
                continue;
            }
            $data[$key] = (string) $_POST[$key] ?: $value;
        }

        // beim ersten Aufruf die Angaben aus dem Antrag anzeigen, danach die Eingaben aus dem Formular
        // (Vor- und Nachname sind nicht änderbar und werden deshalb nicht mitgesendet)
        $isSubmitted = $this->request->getMethod() === 'POST';
        foreach ([...self::FIELDS, ...array_keys(User::AUFGABEN)] as $key) {
            if (!isset($this->data[$key])) {
                throw new \RuntimeException($key . ' is missing');
            }
            if (!$isSubmitted || in_array($key, ['vorname', 'nachname'], true)) {
                $data[$key] = $this->data[$key];
            }
        }
        $data['geburtstag'] = User::makeDateTime($this->data['geburtstag']);

        return $this->render('AufnahmeController/form', [
            'countryNames' => UserController::COUNTRY_NAMES,
            'aufgabenLabels' => User::AUFGABEN,
            ...$this->data,
            ...$data,
            'username' => (string) $_POST['username'] ?: $this->suggestUsername(),
            'password' => '',
            'password2' => '',
            'voreinstellung_adresse' => (int) ($_POST['voreinstellung_adresse'] ?? -1),
            'voreinstellung_email' => (int) ($_POST['voreinstellung_email'] ?? -1),
            'voreinstellung_geburtstag' => (int) ($_POST['voreinstellung_geburtstag'] ?? -1),
        ]);
    }

    private function save(): void
    {
        $user = new User(
            username: $this->username,
            password: $this->password,
            email: $this->data['user_email'],
            ldap: $this->ldap,
            userRepository: $this->userRepository,
        );

        $user->set('vorname', $this->data['vorname']);
        $user->set('nachname', $this->data['nachname']);

        $userController = new UserController(emailService: $this->emailService, userRepository: $this->userRepository);
        $userController->request = $this->request;
        $userController->copyFromForm($user);

        if (isset($this->data['geburtstag'])) {
            $user->set('geburtstag', $this->data['geburtstag']);
        }

        $this->userRepository->save($user, createdBySelf: true);

        $this->saveUserAgreement($user, 'Kenntnisnahme', (int) $this->data['kenntnisnahme_datenverarbeitung_text'], new \DateTimeImmutable($this->data['kenntnisnahme_datenverarbeitung']));
        $this->saveUserAgreement($user, 'Einwilligung', (int) $this->data['einwilligung_datenverarbeitung_text'], new \DateTimeImmutable($this->data['einwilligung_datenverarbeitung']));

        foreach (['mitglieder', 'newsletter'] as $groupName) {
            $this->groupRepository->addMemberIgnoringListenerErrors($groupName, $this->username);
        }

        $curl = curl_init('http://aufnahme:8080/onboarding/?token=' . $this->token);
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'DELETE');
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_exec($curl);

        $this->currentUser->logIn($user); // Status neu laden

        $this->sendMailToActivationTeam($user);
    }

    private function saveUserAgreement(User $user, string $name, int $version, \DateTimeInterface $timestamp): void
    {
        $agreement = $this->agreementRepository->findOneByNameAndVersion($name, $version) ?? throw \OutOfBoundsException("could not find agreement with name '$name' and version $version.");
        $userAgreement = new UserAgreement(
            user: $user,
            agreement: $agreement,
            action: UserAgreementAction::Accept,
            timestamp: $timestamp,
        );
        $this->userAgreementRepository->persist($userAgreement);
    }

    /**
     * @throws RuntimeException on error
     */
    private function sendMailToActivationTeam(User $newUser): void
    {
        $text = $this->renderToString('mails/account-activated', [
            'id' => $newUser->get('id'),
            'fullName' => $newUser->get('fullName'),
            'email' => $newUser->get('email'),
            'return' => $return = new \stdclass,
        ]);

        $this->emailService->sendToGroup('aktivierung', $return->subject, $text);
    }
}

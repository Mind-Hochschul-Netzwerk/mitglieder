<?php
namespace App\Repository;

/**
 * @author Henrik Gebauer <mensa@henrik-gebauer.de>
 * @license https://creativecommons.org/publicdomain/zero/1.0/ CC0 1.0
 */

use App\Model\User;
use App\Model\UserInfo;
use App\Service\Ldap;
use App\Service\UserMailListener;
use Hengeb\Db\Db;
use RuntimeException;

/**
 * Repräsentiert ein User
 */
class UserRepository
{
    /** @var UserMailListener[] */
    private array $mailListeners = [];

    public function __construct(
        private Ldap $ldap,
        private Db $db,
    ) {}

    public function addMailListener(UserMailListener $listener): void
    {
        $this->mailListeners[] = $listener;
    }

    /**
     * @return UserInfo[]
     */
    public function getAllUserinfos(): array
    {
        return array_map(
            fn($row) => new UserInfo(null, $row['id'], $row['username'], $row['vorname'] . ' ' . $row['nachname']),
            $this->db->query('SELECT username, vorname, nachname, id FROM mitglieder')->getAll()
        );
    }

    /**
     * Lädt einen User aus der Datenbank und gibt ein User-Objekt zurück (oder null)
     */
    public function findOneById(int $id): ?User
    {
        $user = new User(ldap: $this->ldap, userRepository: $this);

        $data = $this->db->query('SELECT '. implode(',', User::getAllKeys()) . ' FROM mitglieder WHERE id=:id', ['id' => $id])->getRow();
        if (!$data) {
            return null;
        }

        $user->ldapEntry = $this->ldap->getEntryByUsername($data['username']);

        if (!$user->ldapEntry) {
            throw new RuntimeException("user with ID $id does not exist in LDAP", 1754852333);
        }

        $data['vorname'] = $user->ldapEntry->getAttribute('givenName')[0];
        $data['nachname'] = $user->ldapEntry->getAttribute('sn')[0];

        // typsicheres Setzen der Daten
        foreach ($data as $key => $value) {
            $user->setData($key, $value, false);
        }

        $user->hashedPassword = $user->ldapEntry->getAttribute('userPassword')[0] ?? '';
        $mail = Ldap::splitMail($user->ldapEntry->getAttribute('mail'));
        $user->setEmail($mail['email']);
        $user->setOrgEmail($mail['org'] ?? '');

        return $user;
    }

    /**
     * Lädt ein User zu einer gegebenen E-Mail-Adresse
     */
    public function findOneByEmail(string $email, bool $includeMarkedInvalid = false): ?User
    {
        $entry = $this->ldap->getEntryByEmail($email, $includeMarkedInvalid);
        if (!$entry) {
            return null;
        }
        $id = intval($entry->getAttribute('employeeNumber')[0]);
        return $this->findOneById($id);
    }

    /**
     * Lädt ein User zu einer gegebenen E-Mail-Adresse
     */
    public function findOneByUsername(string $username): ?User
    {
        $entry = $this->ldap->getEntryByUsername($username);
        if (!$entry) {
            return null;
        }
        $id = intval($entry->getAttribute('employeeNumber')[0]);
        return $this->findOneById($id);
    }

    public function isUsernameAvailable(string $username): bool
    {
        if (!User::isUsernameAllowed($username)) {
            return false;
        }
        $existingId = $this->getIdByUsername($username);
        if ($existingId !== null) {
            return false;
        }
        $id = $this->db->query('SELECT id FROM deleted_usernames WHERE username = :username', ['username' => $username])->get();
        if ($id) {
            return false;
        }
        return true;
    }

    /**
     * Gibt eine User-ID zu einer E-Mail-Adresse zurück.
     * Durchsucht *nur* die aktuellen Adressen, nicht die noch zu setzenden.
     */
    public function getIdByEmail(string $email): ?int
    {
        $entry = $this->ldap->getEntryByEmail($email);
        if (!$entry) {
            return null;
        }
        return intval($entry->getAttribute('employeeNumber')[0]);
    }

    /**
     * Gibt eine User-ID zu einem Benutzernamen zurück.
     */
    public function getIdByUsername(string $username): ?int
    {
        $id = $this->db->query('SELECT id FROM mitglieder WHERE username=:username', ['username' => $username])->get();
        if ($id === null) {
            return null;
        }
        return intval($id);
    }

    /**
     * Remove user data
     *
     * @throws \RuntimeException if the user is a privileged user (cannot be deleted) or if there is a problem with sending mails
     * @return void
     */
    public function delete(User $user): void
    {
        if ($user->isMemberOfGroup('rechte')) {
            throw new \RuntimeException('Ein Benutzer mit den Rechten zur Rechteverwaltung darf nicht gelöscht werden.', 1637336416);
        }

        $user->deleteResources();

        // delete LDAP entry (will also delete memberships in groups)
        $this->ldap->deleteUser($user->get('username'));

        $db = $this->db;
        $db->query('INSERT INTO deleted_usernames SET id = :id, username = :username', [
            'id' => $user->get('id'),
            'username' => $user->get('username')
        ]);
        $db->query('DELETE FROM mitglieder WHERE id = :id', ['id' => $user->get('id')]);
    }

    public function deleteDatabaseEntryByUsername(string $username): void
    {
        $this->db->query('DELETE FROM mitglieder WHERE username = :username', ['username' => $username]);
    }

    /** Speichert nur den Dateinamen des Profilbilds, ohne die LDAP-Daten zu ändern. */
    public function saveProfilePicture(User $user, string $fileName): void
    {
        if ($user->isDeleted() || $user->get('id') <= 0) {
            throw new \LogicException('Das Profilbild benötigt ein bestehendes Benutzerkonto.');
        }
        $values = ['id' => $user->get('id'), 'profilbild' => $fileName];
        $result = $this->db->query('UPDATE mitglieder SET profilbild=:profilbild WHERE id=:id', $values);
        // Bei gleichem Dateinamen meldet MySQL ebenfalls 0 geänderte Zeilen.
        if ($result->getRowCount() === 0) {
            $row = $this->db->query('SELECT id FROM mitglieder WHERE id=:id AND profilbild=:profilbild', $values)->getRow();
            if (!$row) {
                throw new RuntimeException('Das Profilbild konnte nicht gespeichert werden.');
            }
        }
    }

    /**
     * Speichert den Benutzer in der Datenbank
     *
     * @param bool $createdBySelf ein neues Mitglied legt sich selbst an und wird als letzte*r Bearbeiter*in vermerkt
     * @return void
     */
    public function save(User $user, bool $createdBySelf = false): void
    {
        if ($user->isDeleted()) {
            throw new \LogicException('user deleted', 1612567531);
        }

        $ldapData = [
            'givenName' => $user->get('vorname'),
            'familyName' => $user->get('nachname'),
            'fullName' => $user->get('fullName'),
            'email' => $user->get('email'),
            'orgEmail' => $user->get('orgEmail'),
        ];
        if ($user->hasPasswordChanged()) {
            $ldapData['password'] = $user->getPassword();
        }

        // Query bauen
        $values = [];
        foreach (User::getAllKeys() as $feld) {
            if (in_array($feld, ['id'], true)) {
                continue;
            }

            $value = $user->data[$feld];
            $values[$feld] = $value;
        }

        $setQuery = implode(', ', array_map(function($i) {
            return "$i = :$i";
        }, array_keys($values)));

        // neuen Benutzer anlegen
        if ($user->data['id'] === null) {
            $id = (int) $this->db->query("INSERT INTO mitglieder SET $setQuery", $values)->getInsertId();
            $user->setData('id', $id);

            // die ID steht erst nach dem Anlegen fest
            if ($createdBySelf) {
                $this->db->query('UPDATE mitglieder SET db_modified_user_id = id WHERE id = :id', ['id' => $id]);
                $user->setData('db_modified_user_id', $id);
            }

            $ldapData['id'] = $user->get('id');
            $user->ldapEntry = $this->ldap->addUser($user->get('username'), $ldapData);
        } else {
            $values['id'] = (int)$user->get('id');
            $this->db->query("UPDATE mitglieder SET $setQuery WHERE id=:id", $values);
            $this->ldap->modifyUser($user->get('username'), $ldapData);

            if ($this->mailListeners && $this->mailChanged($user)) {
                foreach ($this->mailListeners as $listener) {
                    $listener->mailChanged($user->get('username'));
                }
            }
        }
    }
    /**
     * Hat sich die Adresse oder MHN-Adresse gegenüber dem zuletzt geladenen LDAP-Eintrag geändert?
     */
    private function mailChanged(User $user): bool
    {
        if ($user->ldapEntry === null) {
            return true;
        }
        $old = Ldap::splitMail($user->ldapEntry->getAttribute('mail') ?? []);
        return $old['email'] !== $user->get('email') || ($old['org'] ?? '') !== (string) $user->get('orgEmail');
    }
}

<?php
declare(strict_types=1);
namespace App\Service;

/**
 * @author Henrik Gebauer <mensa@henrik-gebauer.de>
 * @license https://creativecommons.org/publicdomain/zero/1.0/ CC0 1.0
 */

use App\Model\MailAddress;
use Symfony\Component\Ldap\Ldap as SymfonyLdap;
use Symfony\Component\Ldap\Adapter\ExtLdap\Adapter as SymfonyLdapAdapter;
use Symfony\Component\Ldap\Adapter\ExtLdap\Connection as SymfonyLdapConnection;
use Symfony\Component\Ldap\Exception\InvalidCredentialsException;
use Symfony\Component\Ldap\Entry;

/**
 * ldap connection
 */
class Ldap
{
    private SymfonyLdap $ldap;
    // SymfonyLdap keeps its adapter private with no getter, but we need the raw
    // ext_ldap resource for ldap_exop_passwd(), so we hold the adapter ourselves
    private SymfonyLdapAdapter $adapter;

    public function __construct(
        private string $host,
        private string $bindDn,
        private string $bindPassword,
        private string $peopleDn,
        private string $groupsDn,
    )
    {
        $this->adapter = new SymfonyLdapAdapter(['connection_string' => $host]);
        $this->ldap = new SymfonyLdap($this->adapter);
        $this->bind();
    }

    private function bind(): void
    {
        $this->ldap->bind($this->bindDn, $this->bindPassword);
    }

    public function checkPassword(string $username, string $password): bool
    {
        $valid = false;
        try {
            $this->ldap->bind($this->getDnByUsername($username), $password);
            $valid = true;
        } catch (InvalidCredentialsException) {
        }
        $this->bind();
        return $valid;
    }

    public function getAll(): array
    {
        // Beim Abgleich würde ein Lesefehler sonst als leeres Verzeichnis gelten.
        $result = $this->ldap->query($this->peopleDn, '(objectClass=inetOrgPerson)')->execute();
        $list = [];
        foreach ($result as $user) {
            $list[] = self::entryToMember($user);
        }
        return $list;
    }

    /**
     * @return array{id: mixed, username: string, givenName: string, familyName: string, fullName: string, email: string, orgEmail: ?string}
     */
    private static function entryToMember(Entry $user): array
    {
        $mail = self::splitMail($user->getAttribute('mail'));
        return [
            'id' => $user->getAttribute('employeeNumber')[0],
            'username' => $user->getAttribute('cn')[0],
            'givenName' => $user->getAttribute('givenName')[0],
            'familyName' => $user->getAttribute('sn')[0],
            'fullName' => $user->getAttribute('displayName')[0],
            'email' => $mail['email'],
            'orgEmail' => $mail['org'],
        ];
    }

    /** Mitgliedsdaten wie in getAll() zu einem Benutzernamen */
    public function getMemberByUsername(string $username): ?array
    {
        $entry = $this->getEntryByUsername($username);
        return $entry ? self::entryToMember($entry) : null;
    }

    /**
     * Splits the (possibly multi-valued) `mail` attribute into the org email
     * (index 0, only present if there are two values) and the personal email
     * (the remaining/only value).
     *
     * @return array{org: ?string, email: string}
     */
    public static function splitMail(array $mail): array
    {
        $mail = array_values($mail);
        if (count($mail) >= 2) {
            return ['org' => $mail[0], 'email' => $mail[1]];
        }
        return ['org' => null, 'email' => $mail[0] ?? ''];
    }

    public function getUserIdsByQuery(string $query): array
    {
        try {
            $result = $this->ldap->query($this->peopleDn, '(&(objectclass=inetOrgPerson)' . $query . ')')->execute();
        } catch (\Exception) {
            return [];
        }
        return array_map(fn($userEntry) => $userEntry->getAttribute('employeeNumber')[0], $result->toArray());
    }

    public function getEntryByUsername(string $username): ?Entry
    {
        try {
            $result = $this->ldap->query($this->peopleDn, '(&(objectclass=inetOrgPerson)(cn=' . ldap_escape($username) . '))')->execute();
        } catch (\Exception) {
            return null;
        }
        if ($result) {
            return $result[0];
        } else {
            return null;
        }
    }

    /**
     * @return string[]
     */
    public function getAllValidEmails(): array
    {
        try {
            $result = $this->ldap->query($this->peopleDn, '(&(objectClass=inetOrgPerson)(!(mail=*.invalid)))')->execute();
        } catch (\Exception) {
            return [];
        }
        $list = [];
        foreach ($result as $user) {
            $list[] = self::splitMail($user->getAttribute('mail'))['email'];
        }
        return $list;
    }

    /**
     * Finds a user by their personal email address. Matches only against the
     * personal address, never against the org email, so that a shared org
     * mailbox cannot be used to log in as or reset the password of the member
     * it belongs to. Mit $includeMarkedInvalid wird auch die Adresse gefunden, die mit Grund/Datum als
     * ungültig markiert wurde (für den Passwort-Reset).
     */
    public function getEntryByEmail(string $email, bool $includeMarkedInvalid = false): ?Entry
    {
        $escaped = ldap_escape($email);
        // mit $includeMarkedInvalid auch als ungültig markierte Adressen (name@example.com.GRUND.JJJJ-MM-TT.invalid)
        $filter = $includeMarkedInvalid
            ? '(|(mail=' . $escaped . ')(mail=' . $escaped . '.*.invalid))'
            : '(mail=' . $escaped . ')';
        try {
            $result = $this->ldap->query($this->peopleDn, '(&(objectclass=inetOrgPerson)' . $filter . ')')->execute();
        } catch (\Exception) {
            return null;
        }
        foreach ($result as $entry) {
            $stored = self::splitMail($entry->getAttribute('mail'))['email'];
            if ($includeMarkedInvalid && MailAddress::isMarked($stored)) {
                $stored = MailAddress::restore($stored);
            }
            if (strcasecmp($stored, $email) === 0) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * Finds users whose `mail` attribute (org or personal address) matches an
     * LDAP filter, returning both parts of the mail attribute for each match.
     * Used by the search feature, which needs to tell whether a match came
     * from the (always public) org email or the (optionally hidden) personal
     * one.
     *
     * @return array<array{id: int, org: ?string, email: string}>
     */
    public function findMailMatches(string $query): array
    {
        try {
            $result = $this->ldap->query($this->peopleDn, '(&(objectclass=inetOrgPerson)' . $query . ')')->execute();
        } catch (\Exception) {
            return [];
        }
        return array_map(fn($entry) => [
            'id' => (int) $entry->getAttribute('employeeNumber')[0],
            ...self::splitMail($entry->getAttribute('mail')),
        ], $result->toArray());
    }

    private function setAttributes(Entry $entry, array $data): void
    {
        if (!empty($data['givenName'])) {
            $entry->setAttribute('givenName', [$data['givenName']]);
        }
        if (!empty($data['familyName'])) {
            $entry->setAttribute('sn', [$data['familyName']]);
        }
        if (!empty($data['fullName'])) {
            $entry->setAttribute('displayName', [$data['fullName']]);
        }
        if (array_key_exists('email', $data) || array_key_exists('orgEmail', $data)) {
            // both keys are always supplied together by UserRepository::save(), so neither
            // address is ever lost when only one of them actually changed
            $orgEmail = $data['orgEmail'] ?? null;
            $entry->setAttribute('mail', $orgEmail ? [$orgEmail, $data['email']] : [$data['email']]);
        }
        if (!empty($data['description'])) {
            $entry->setAttribute('description', [$data['description']]);
        }
        if (!empty($data['id'])) {
            $entry->setAttribute('employeeNumber', [$data['id']]);
        }
    }

    public function addUser(string $username, array $data): Entry
    {
        $dn = $this->getDnByUsername($username);
        $entry = new Entry($dn, [
            'objectClass' => ['inetOrgPerson', 'top'],
            'cn' => [$username],
            'givenName' => ['-'],
            'sn' => ['-'],
            'mail' => ['no@mail.invalid'],
            'userPassword' => ['{CRYPT}! no login'],
            'employeeNumber' => ['0'],
            'displayName' => ['-'],
        ]);
        $this->setAttributes($entry, $data);
        $this->ldap->getEntryManager()->add($entry);
        $this->storePassword($username, $data['password'] ?? '');
        return $entry;
    }

    public function modifyUser(string $username, array $data): bool
    {
        $entry = $this->getEntryByUsername($username);
        if (!$entry) {
            return false;
        }
        $this->setAttributes($entry, $data);
        $this->ldap->getEntryManager()->update($entry);
        $this->storePassword($username, $data['password'] ?? '');
        return true;
    }

    public function deleteUser(string $username): void
    {
        try {
            $this->ldap->getEntryManager()->remove(new Entry($this->getDnByUsername($username)));
        } catch (\Exception) {
        }
    }

    public function storePassword(string $username, string $password): void
    {
        if (empty($password)) {
            return;
        }
        $dn = $this->getDnByUsername($username);
        $connection = $this->adapter->getConnection();
        assert($connection instanceof SymfonyLdapConnection);
        ldap_exop_passwd(
            $connection->getResource(),
            user: $dn,
            old_password: '',
            new_password: $password,
        );
    }

    public function getBindDn(): string { return $this->bindDn; }

    public function getDnByUsername(string $username): string
    {
        return 'cn=' . ldap_escape($username) . ',' . $this->peopleDn;
    }

    public function getDnByGroupName(string $name): string
    {
        return 'cn=' . ldap_escape($name) . ',' . $this->groupsDn;
    }

    public function getUsernameFromDn(string $dn): ?string
    {
        $prefix = 'cn=';
        $suffix = ',' . $this->peopleDn;
        if (!str_starts_with($dn, $prefix) || !str_ends_with($dn, $suffix)) {
            return null;
        }
        return substr($dn, strlen($prefix), -strlen($suffix));
    }

    public function getGroupEntry(string $name): ?Entry
    {
        try {
            $result = $this->ldap->query(
                $this->groupsDn,
                '(&(objectClass=groupOfNames)(cn=' . ldap_escape($name) . '))'
            )->execute();
        } catch (\Exception) {
            return null;
        }
        return $result[0] ?? null;
    }

    /** @return Entry[] */
    public function getAllGroupEntries(): array
    {
        try {
            $result = $this->ldap->query($this->groupsDn, '(objectClass=groupOfNames)')->execute();
        } catch (\Exception) {
            return [];
        }
        return $result->toArray();
    }

    public function addGroupEntry(Entry $entry): void
    {
        $this->ldap->getEntryManager()->add($entry);
    }

    public function updateGroupEntry(Entry $entry): void
    {
        $this->ldap->getEntryManager()->update($entry);
    }

    public function deleteGroup(string $name): void
    {
        try {
            $this->ldap->getEntryManager()->remove(new Entry($this->getDnByGroupName($name)));
        } catch (\Exception) {}
    }

    public function isUserMemberOfGroup(string $username, string $group): bool
    {
        $query = '(&(objectclass=groupOfNames)(cn=' . ldap_escape($group) . ')(member=' . $this->getDnByUsername($username) . '))';
        $entry = $this->ldap->query($this->groupsDn, $query)->execute()[0];
        return !empty($entry);
    }

    /**
     * @throws \InvalidArgumentException username does not exist
     * @throws \OutOfRangeException group does not exist
     */
    public function addUserToGroup(string $username, string $group): void
    {
        if ($this->isUserMemberOfGroup($username, $group)) {
            return;
        }
        $userEntry = $this->getEntryByUsername($username);
        if (!$userEntry) {
            throw new \InvalidArgumentException('no such user: ' . $username, 1612375712);
        }
        $entry = $this->ldap->query($this->groupsDn, '(&(objectclass=groupOfNames)(cn=' . ldap_escape($group) . '))')->execute()[0];
        if (!$entry) {
            throw new \OutOfRangeException('invalid group name: ' . $group, 1612375711);
        }
        $member = $entry->getAttribute('member');
        $member[] = $this->getDnByUsername($username);
        $entry->setAttribute('member', $member);
        $this->ldap->getEntryManager()->update($entry);
    }

    public function removeUserFromGroup(string $username, string $group): void
    {
        $query = '(&(objectclass=groupOfNames)(cn=' . ldap_escape($group) . ')(member=' . $this->getDnByUsername($username) . '))';
        $entry = $this->ldap->query($this->groupsDn, $query)->execute()[0];
        if (!$entry) {
            return;
        }
        $member = $entry->getAttribute('member');
        $lowerUsername = strtolower($username);
        foreach ($member as $i=>$dn) {
            preg_match('/^cn=(.*?),/', $dn, $matches);
            if ($lowerUsername === strtolower($matches[1])) {
                unset($member[$i]);
                break;
            }
        }
        $member = array_values($member);
        $entry->setAttribute('member', $member);
        $this->ldap->getEntryManager()->update($entry);
    }

    public function getGroupsByUsername(string $username): array
    {
        $query = '(&(objectclass=groupOfNames)(member=' . $this->getDnByUsername($username) . '))';
        $result = $this->ldap->query($this->groupsDn, $query)->execute();
        $groups = [];
        foreach ($result as $group) {
            $groups[] = $group->getAttribute('cn')[0];
        }
        return $groups;
    }

    public function getIdsByGroup(string $groupName): array
    {
        $result = $this->ldap->query($this->groupsDn, '(cn=' . ldap_escape($groupName) . ')')->execute();

        if (!$result) {
            throw new \OutOfRangeException('invalid group name: ' . $groupName, 1614374821);
        }

        $members = $result[0]->getAttribute('member');

        $ids = array_map(function ($dn) {
            if (substr($dn, 0, strlen('cn=')) !== 'cn=') {
                return null;
            }
            if (substr($dn, -strlen($this->peopleDn)) !== $this->peopleDn) {
                return null;
            }
            $username = substr(substr($dn, strlen('cn=')), 0, -1-strlen($this->peopleDn));
            $user = $this->getEntryByUsername($username);
            return intval($user->getAttribute('employeeNumber')[0]);
        }, $members);

        return array_filter($ids);
    }

    /**
     * @return array [
     *  ['name' => group name,
     *   'description' => description,
     *    'users' => [
     *        ['id' => uid, 'username' => username, 'givenName' => first name, 'familyName' => last name, 'fullName' => full name],
     *         ...
     *        ],
     *    ...
     *  ], ... ]
     */
    public function getAllGroups(array $skipMembersOfGroups = []): array
    {
        $query = '(&(objectclass=groupOfNames))';
        $result = $this->ldap->query($this->groupsDn, $query)->execute();
        $groups = [];
        foreach ($result as $group) {
            $groupName = $group->getAttribute('cn')[0];
            if (in_array($groupName, $skipMembersOfGroups, true)) {
                $members = [];
            } else {
                $members = array_map(function ($dn) {
                    if (substr($dn, 0, strlen('cn=')) !== 'cn=') {
                        return null;
                    }
                    if (substr($dn, -strlen($this->peopleDn)) !== $this->peopleDn) {
                        return null;
                    }
                    $username = substr(substr($dn, strlen('cn=')), 0, -1-strlen($this->peopleDn));
                    $user = $this->getEntryByUsername($username);
                    return [
                        'id' => $user->getAttribute('employeeNumber')[0],
                        'username' => $user->getAttribute('cn')[0],
                        'givenName' => $user->getAttribute('givenName')[0],
                        'familyName' => $user->getAttribute('sn')[0],
                        'fullName' => $user->getAttribute('displayName')[0],
                    ];
                }, $group->getAttribute('member'));
                $members = array_filter($members, function ($entry) {
                    return $entry !== null;
                });
            }
            $groups[] = [
                'name' => $groupName,
                'description' => empty($group->getAttribute('description')) ? '' : $group->getAttribute('description')[0],
                'users' => $members
            ];
        }
        return $groups;
    }
}

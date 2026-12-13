<?php
namespace App\Libraries;

use Config\Database;

/** HMAC service-only projection; never exposes financial or emergency details. */
class PresenterRegistration
{
    public static function forEvent(array $event, ?int $presentationId = null, ?string $orderId = null): array
    {
        $affectedPresentations = null;
        if ($orderId !== null) {
            // Include removed guests: cancellations and swaps must invalidate prior approvals.
            $affectedGuests = Database::connect('registration')->table('guests g')->select('g.ContactID,g.Email')
                ->join('companyguestlists l', 'l.CompanyID=g.InvitedByCompanyID')->where('l.EventID', (int)$event['EventID'])
                ->where('g.RegistrationOrderID', $orderId)->limit(101)->get()->getResultArray();
            if (count($affectedGuests) > 100) throw new \RuntimeException('too_many_order_guests');
            $contactIds = array_values(array_unique(array_filter(array_map(fn($g) => (int)($g['ContactID'] ?? 0), $affectedGuests))));
            $guestEmails = array_values(array_unique(array_filter(array_map(fn($g) => strtolower(trim((string)($g['Email'] ?? ''))), $affectedGuests))));
            if (!$contactIds && !$guestEmails) return [];
            $matches = Database::connect()->table('authors a')->select('a.PresentationID')->join('contacts c', 'c.ContactID=a.ContactID', 'left')->groupStart();
            if ($contactIds) $matches->whereIn('a.ContactID', $contactIds);
            if ($guestEmails) {
                if ($contactIds) $matches->orWhereIn('LOWER(TRIM(c.Email))', $guestEmails);
                else $matches->whereIn('LOWER(TRIM(c.Email))', $guestEmails);
            }
            $matchedRows = $matches->groupEnd()->limit(10001)->get()->getResultArray();
            if (count($matchedRows) > 10000) throw new \RuntimeException('too_many_presentations');
            $affectedPresentations = array_values(array_unique(array_column($matchedRows, 'PresentationID')));
            if (!$affectedPresentations) return [];
        }
        $query = Database::connect()->table('authors a')
            ->select('a.AuthorID,a.PresentationID,a.Presenter,a.ContactID,c.Email,p.SessionID')
            ->join('contacts c', 'c.ContactID=a.ContactID', 'left')
            ->join('presentations p', 'p.PresentationID=a.PresentationID')
            ->join('sessions s', 's.SessionID=p.SessionID', 'left')
            ->groupStart()->where('s.EventID', (int)$event['EventID'])
            ->orGroupStart()->where('p.SessionID', null)->where('p.Event', $event['Name'])->where('p.Year', $event['Year'])->groupEnd()->groupEnd()
            ->groupStart()->where('p.Status', 'active')->orWhere('p.Status', null)->groupEnd();
        if ($affectedPresentations !== null) $query->whereIn('p.PresentationID', $affectedPresentations);
        if ($presentationId !== null) $query->where('p.PresentationID', $presentationId);
        $authors = $query->limit(10001)->get()->getResultArray();
        if (count($authors) > 10000) throw new \RuntimeException('too_many_authors');
        if (!$authors) return [];
        $emails = array_values(array_unique(array_filter(array_map(fn($a) => strtolower(trim((string)($a['Email'] ?? ''))), $authors))));
        $contacts = array_values(array_unique(array_filter(array_map(fn($a) => (int)($a['ContactID'] ?? 0), $authors))));
        $guests = Database::connect('registration')->table('guests g')
            ->select('g.GuestID,g.ContactID,g.Email,g.Type,g.ConfirmationStatus,g.RegistrationOrderID,g.RegistrationOrderAttendeeID')
            ->join('companyguestlists l', 'l.CompanyID=g.InvitedByCompanyID')
            ->where('l.EventID', (int)$event['EventID'])->where('g.DeletedAt', null);
        $guests->groupStart();
        if ($contacts) $guests->whereIn('g.ContactID', $contacts);
        if ($emails) {
            if ($contacts) $guests->orWhereIn('LOWER(TRIM(g.Email))', $emails);
            else $guests->whereIn('LOWER(TRIM(g.Email))', $emails);
        }
        if (!$contacts && !$emails) $guests->where('g.GuestID', -1);
        $rows = $guests->groupEnd()->orderBy('g.GuestID', 'DESC')->limit(10001)->get()->getResultArray();
        if (count($rows) > 10000) throw new \RuntimeException('too_many_registrations');
        $byContact = []; $byEmail = [];
        foreach ($rows as $g) {
            $cid = (int)($g['ContactID'] ?? 0);
            $email = strtolower(trim((string)($g['Email'] ?? '')));
            if ($cid > 0 && !isset($byContact[$cid])) $byContact[$cid] = $g;
            if ($email !== '' && !isset($byEmail[$email])) $byEmail[$email] = $g;
        }
        return array_map(function ($a) use ($byContact, $byEmail) {
            $email = strtolower(trim((string)($a['Email'] ?? '')));
            $cid = (int)($a['ContactID'] ?? 0);
            $g = $byContact[$cid] ?? ($email !== '' ? ($byEmail[$email] ?? null) : null);
            return ['authorId' => (int)$a['AuthorID'], 'presentationId' => (int)$a['PresentationID'],
                'sessionId' => !empty($a['SessionID']) ? (int)$a['SessionID'] : null,
                'presenter' => (int)($a['Presenter'] ?? 0) === 1, 'email' => $email,
                'badge' => $g ? (int)$g['GuestID'] : null, 'registrationType' => $g['Type'] ?? null,
                'state' => !$g ? 'not_registered' : (($g['ConfirmationStatus'] ?? '') === 'confirmed' ? 'registered' : 'pending'),
                'orderId' => $g['RegistrationOrderID'] ?? null, 'attendeeId' => $g['RegistrationOrderAttendeeID'] ?? null];
        }, $authors);
    }

    /** Explicit discount proposal only; never removes existing co-presenters. */
    public static function designateClaim(array $event, int $presentationId, int $contactId): void
    {
        $rows = self::forEvent($event, $presentationId);
        $ids = array_column($rows, 'authorId');
        if (!$ids || $contactId <= 0) throw new \RuntimeException('presenter_author_mismatch');
        $q = Database::connect()->table('authors')->whereIn('AuthorID', $ids)->where('ContactID', $contactId);
        if (!(clone $q)->countAllResults()) throw new \RuntimeException('presenter_author_mismatch');
        if (!$q->update(['Presenter' => 1])) throw new \RuntimeException('presenter_update_failed');
    }
}

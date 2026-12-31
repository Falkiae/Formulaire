"""Nettoie les clients Zenbooker + Accountable + l'historique des prestations
et produit un fichier SQL rejouable pour phpMyAdmin, plus un classeur de contrôle.

Usage : python3 -I build.py <dossier des données> <dossier de sortie>
"""
import collections
import csv
import datetime as dt
import json
import os
import re
import secrets
import sqlite3
import sys
import unicodedata
from zoneinfo import ZoneInfo

import openpyxl
import phonenumbers

SRC, OUT = sys.argv[1], sys.argv[2]
BXL, UTC = ZoneInfo('Europe/Brussels'), ZoneInfo('UTC')
TODAY = dt.datetime.now(BXL)


def pairs(name):
    """« a=b;c=d » d'une variable d'environnement."""
    return {k.strip(): v.strip() for k, v in (x.split('=', 1) for x in os.environ.get(name, '').split(';') if '=' in x)}


CREW = pairs('KN_CREW')      # identifiant d'équipier Zenbooker -> prénom
GIVE = pairs('KN_GIVE')      # prénom -> prénom qui reprend ses rendez-vous
BEST = os.environ.get('KN_BEST', '')   # registre officiel des adresses (openaddress-bewal.csv)
INTERNAL_EMAILS = {e.strip().lower() for e in os.environ.get('KN_INTERNAL_EMAILS', '').split(',') if e.strip()}
INTERNAL_DOMAINS = {'keepnew.be'}

report = collections.defaultdict(list)   # feuille -> lignes
counts = collections.Counter()


def fold(s):
    s = unicodedata.normalize('NFKD', s or '')
    return ''.join(c for c in s if not unicodedata.combining(c)).lower().strip()


def clean(s):
    return re.sub(r'\s+', ' ', (s or '').replace('\u00a0', ' ')).strip()


# ---------------------------------------------------------------- e-mails
EMAIL_RE = re.compile(r'^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$')
DOMAIN_FIX = {
    'gmail.con': 'gmail.com', 'gmail.co': 'gmail.com', 'gmial.com': 'gmail.com', 'gmai.com': 'gmail.com',
    'gmail.fr': 'gmail.com', 'gmail.be': 'gmail.com', 'gamil.com': 'gmail.com', 'gmaill.com': 'gmail.com',
    'gmail.coml': 'gmail.com', 'gmail.cm': 'gmail.com', 'gmal.com': 'gmail.com', 'gnail.com': 'gmail.com',
    'hotmail.con': 'hotmail.com', 'hotmal.com': 'hotmail.com', 'hotmial.com': 'hotmail.com', 'hotmai.com': 'hotmail.com',
    'hotmail.co': 'hotmail.com', 'outlook.be': 'outlook.be', 'outlok.com': 'outlook.com', 'yahoo.fe': 'yahoo.fr',
    'skynet.bz': 'skynet.be', 'live.bz': 'live.be', 'icloud.con': 'icloud.com',
}
FAKE_LOCAL = re.compile(r'^(test\d*|tests|essai|xxx+|aaa+|a|no|none|non|pas|noemail|nomail|no-?mail|sansmail|pasdemail|na|n\.a)$')
OWNER_NAMES = {fold(n) for n in os.environ.get('KN_OWNER_NAMES', '').split(',') if n.strip()}
FAKE_DOMAIN = {'test.com', 'test.be', 'example.com', 'example.be', 'exemple.com', 'mail.com.test', 'a.com', 'aa.com', 'xxx.com'}


def norm_email(raw):
    e = clean(raw).lower().strip('.,;<>"\' ')
    if not e:
        return '', None
    e = e.replace(' ', '')
    if '@' in e:
        local, dom = e.rsplit('@', 1)
        if dom in DOMAIN_FIX and DOMAIN_FIX[dom] != dom:
            fixed = local + '@' + DOMAIN_FIX[dom]
            return fixed, f'corrigé : {e} → {fixed}'
    if not EMAIL_RE.match(e):
        return '', f'adresse e-mail invalide écartée : {e}'
    return e, None


def is_fake_email(e):
    if not e:
        return False
    local, dom = e.split('@', 1)
    return bool(FAKE_LOCAL.match(local)) or dom in FAKE_DOMAIN


def is_internal_email(e):
    return bool(e) and (e in INTERNAL_EMAILS or e.split('@', 1)[1] in INTERNAL_DOMAINS)


# ---------------------------------------------------------------- téléphones
def norm_phone(raw, country='BE'):
    s = clean(raw)
    if not s:
        return '', ''
    digits = re.sub(r'\D', '', s)
    plus = s.startswith('+')
    if not plus:
        if digits.startswith('00'):
            s = '+' + digits[2:]
        elif digits.startswith('32') and len(digits) in (10, 11):
            s = '+' + digits
        elif digits.startswith('33') and len(digits) == 11:
            s = '+' + digits
        elif len(digits) >= 11:
            s = '+' + digits
        else:
            s = digits
    else:
        s = '+' + digits
    # « +32 0470… » saisi tel quel
    s = re.sub(r'^\+320', '+32', s)
    s = re.sub(r'^\+330', '+33', s)
    s = re.sub(r'^\+3520', '+352', s)
    try:
        n = phonenumbers.parse(s, country)
    except phonenumbers.NumberParseException:
        return '', s
    if not phonenumbers.is_valid_number(n):
        # Numéro belge saisi sans 0 ni indicatif (« 470 12 34 56 »), ou indicatif
        # doublé (« +32 32 470… », « +32 0032 470… ») : on garde la fin du numéro.
        tries = ['+32' + digits]
        if digits.startswith('32'):   # « +32 0033 6… », « +32 352… » : numéro étranger précédé de +32
            tries += ['+' + digits[4:]] if digits.startswith('3200') else []
            tries += ['+' + digits[2:]]
        if '32' in digits[:-8]:
            tries += ['+32' + digits[-9:], '+32' + digits[-8:]]
        for t in tries:
            try:
                n2 = phonenumbers.parse(t, None)
            except phonenumbers.NumberParseException:
                continue
            if phonenumbers.is_valid_number(n2):
                n = n2
                break
        else:
            return '', s
    e164 = phonenumbers.format_number(n, phonenumbers.PhoneNumberFormat.E164)
    if e164.startswith('+32'):
        shown = phonenumbers.format_number(n, phonenumbers.PhoneNumberFormat.NATIONAL)
    else:
        shown = phonenumbers.format_number(n, phonenumbers.PhoneNumberFormat.INTERNATIONAL)
    return e164, shown


# ---------------------------------------------------------------- noms
LEGAL = re.compile(r'\b(srl|sprl|sa|nv|bv|bvba|asbl|vzw|scrl|scs|snc|sc|sas|sarl|gmbh|ltd|sprlu|srlu|comm\.?v|cvba|eurl)\b\.?', re.I)
BUSINESS_HINT = re.compile(r'\b(garage|immo|concession|kia|renault|peugeot|volvo|motors?|automobiles?|cars?|group|groupe|services?|'
                           r'societe|société|entreprise|cabinet|clinique|ecole|école|commune|hotel|hôtel|restaurant|bureau|'
                           r'atelier|construct|transport|sport|club|centre|center|shop|boutique|asbl)\b', re.I)
PARTICLES = {'de', 'del', 'della', 'van', 'der', 'den', 'le', 'la', 'du', 'des', 'von', "d'", 'el', 'di', 'da'}


def nice(s):
    s = clean(s)
    if not s:
        return ''
    if s.isupper() or s.islower():
        words = []
        for i, w in enumerate(s.lower().split(' ')):
            if i > 0 and w in PARTICLES:
                words.append(w)
            else:
                words.append('-'.join(p[:1].upper() + p[1:] for p in w.split('-')))
        s = ' '.join(words)
        s = re.sub(r"\b([DL])'(\w)", lambda m: m.group(1) + "'" + m.group(2).upper(), s)
    return s


def split_name(full):
    full = nice(full)
    if not full:
        return '', ''
    parts = full.split(' ')
    return parts[0], ' '.join(parts[1:])


def name_key(s):
    return ' '.join(sorted(re.findall(r'[a-z0-9]{2,}', fold(s))))


def names_compatible(a, b):
    ta = {t for t in re.findall(r'[a-z]{3,}', fold(a))}
    tb = {t for t in re.findall(r'[a-z]{3,}', fold(b))}
    return bool(ta & tb)


TEST_NAME = re.compile(r'\b(test|tests|essai|demo|dummy|fake|azerty|qwerty|asdf|xxx+)\b', re.I)


# ---------------------------------------------------------------- adresses
COUNTRY = {'belgium': 'BE', 'belgique': 'BE', 'belgie': 'BE', 'france': 'FR', 'luxembourg': 'LU', 'netherlands': 'NL',
           'pays-bas': 'NL', 'nederland': 'NL', 'germany': 'DE', 'allemagne': 'DE', 'deutschland': 'DE', 'australia': 'AU',
           'be': 'BE', 'fr': 'FR', 'lu': 'LU', 'nl': 'NL', 'de': 'DE'}
NUM_RE = re.compile(r'^(.*?)[\s,]+(\d+[A-Za-z]?(?:\s?[/\-]\s?\d*[A-Za-z]?)?(?:\s?(?:bte|bt|boite|boîte|bus)\.?\s?\w+)?)$', re.I)
BOX_RE = re.compile(r'^(?:bo[iî]te|bte|bt|bus|b)\.?\s*([A-Za-z0-9\-/]{1,8})$', re.I)


def split_street(st):
    st = clean(st).strip(',')
    m = NUM_RE.match(st)
    number, box = None, None
    if m and m.group(1):
        st, number = m.group(1).strip(' ,'), m.group(2)
        bm = re.search(r'\s?(?:bte|bt|boite|boîte|bus)\.?\s?(\w+)$', number, re.I)
        if bm:
            box = bm.group(1)
            number = number[:bm.start()].strip()
    else:
        m2 = re.match(r'^(\d+[A-Za-z]?)[\s,]+(.*)$', st)   # « 12 rue X »
        if m2:
            number, st = m2.group(1), m2.group(2)
    return nice_street(st), (number or None), box


def nice_street(s):
    s = clean(s)
    if s and (s.isupper() or s.islower()):
        s = s[:1].upper() + s[1:].lower()
    return s[:1].upper() + s[1:] if s else s


def parse_geo(raw):
    """« Rue X 12, 4000 Liège, Belgium » → dict ou None."""
    raw = clean(raw)
    if not raw:
        return None
    parts = [p.strip() for p in raw.split(',') if p.strip()]
    country = 'BE'
    if parts and fold(parts[-1]) in COUNTRY:
        country = COUNTRY[fold(parts[-1])]
        parts = parts[:-1]
    pc_idx = None
    for i in range(len(parts) - 1, -1, -1):
        if re.match(r'^(?:[A-Z]{1,2}-?)?\d{4,5}\b', parts[i]):
            pc_idx = i
            break
    if pc_idx is None and len(parts) >= 2 and fold(parts[-1]) in CITY_PC:
        parts = parts[:-1] + [CITY_PC[fold(parts[-1])] + ' ' + parts[-1]]
        pc_idx = len(parts) - 1
    if pc_idx is None or pc_idx == 0:
        return None
    m = re.match(r'^(?:[A-Z]{1,2}-?)?(\d{4,5})\s*(.*)$', parts[pc_idx])
    postal, city = m.group(1), nice(m.group(2)) or ''
    if not city and pc_idx + 1 < len(parts):
        city = nice(parts[pc_idx + 1])
    street_txt = ', '.join(parts[:pc_idx])
    street, number, box = split_street(street_txt)
    if not street or not city:
        return None
    if country == 'BE' and len(postal) != 4:
        return None
    return {'street': street[:255], 'number': (number or '')[:20] or None, 'box': box, 'postal_code': postal,
            'city': city[:120], 'country': country, 'access_notes': None}


def apply_apt(addr, apt):
    apt = clean(apt)
    if not addr or not apt or TEST_NAME.search(apt):
        return addr
    m = BOX_RE.match(apt)
    if m and not addr.get('box'):
        addr['box'] = m.group(1)[:20]
    elif not addr.get('access_notes'):
        addr['access_notes'] = apt[:500]
    return addr


def addr_key(a):
    return (fold(a['street']).replace(' ', ''), (a['number'] or '').lower().replace(' ', ''), a['postal_code'])


# ---------------------------------------------------------------- dates
def parse_zb_date(s):
    s = clean(s)
    for fmt in ('%b %d, %Y %I:%M %p', '%Y-%m-%d, %I:%M %p', '%b %d, %Y'):
        try:
            return dt.datetime.strptime(s, fmt).replace(tzinfo=BXL)
        except ValueError:
            pass
    return None


def utc(d):
    return d.astimezone(UTC).strftime('%Y-%m-%d %H:%M:%S')


# ---------------------------------------------------------------- lecture
Z = list(csv.DictReader(open(os.path.join(SRC, 'zb.csv'), encoding='utf-8-sig')))
J = list(csv.DictReader(open(os.path.join(SRC, 'jobs.csv'), encoding='utf-8-sig')))


def details(raw):
    """Réponses utiles du client (véhicule, suppléments…) : sans l'eau, sans les « aucun »."""
    out = []
    for part in (clean(x) for x in (raw or '').split(';')):
        question, _, answer = part.rpartition(':')
        if not question or re.search(r'electricit', fold(question)) or re.match(r'(aucun|non\b)', fold(answer)):
            continue
        out.append(f"{clean(question).replace('(optionnel)', '').strip(' ?:!')} : {clean(answer)}")
    return '. '.join(out)


def readable_export(r):
    """Export « lisible » de Zenbooker (fin décembre 2026) → noms de colonnes de l'export brut."""
    hours = float(r['Estimated hours'] or 0)
    return {
        '_id': r['Job ID'], 'job_random_id_text': r['Job number'].lstrip('#'),
        'service_selected_text': r['Services'].replace(';', ' ;').replace('  ', ' '),
        'start_time_for_full_cal_date': f"{r['Date']}, {r['Start time']}",
        'customer_name_text': r['Customer'], 'customer_email_text': r['Email'], 'customer_phone_text': r['Phone'],
        'job_address_geographic_address': r['Address'], 'appartment_unit_floor_number_text': r['Unit'],
        'in_store_job_boolean': 'true' if r['Territory'].startswith('Atelier') else 'false',
        'service_duration_inseconds_number': str(round(hours * 12) * 300),   # au pas de 5 min
        'logged_work_duration_seconds_number': str(round(float(r['Hours worked'] or 0) * 3600)),
        'price_number': r['Total'], 'live_status_text': r['Status'], 'cancel_boolean': '',
        'invoice_fully_paid_boolean': 'true' if r['Invoice status'] == 'Paid' else 'false',
        'assigned_crew_list_list_custom_crew': r['Assigned to'],
        'recurring': clean(r['Recurring']), 'job_notes': clean(r['Job notes']), 'job_details': details(r['Service details']),
    }


if J and 'Job ID' in J[0]:
    J = [readable_export(r) for r in J]
for _i, _r in enumerate(Z):
    _r['_id'] = _r.get('_id') or f'zb{_i}'   # l'export de fin décembre n'a plus d'identifiant
wb = openpyxl.load_workbook(os.path.join(SRC, 'acc.xlsx'), read_only=True)
A_rows = list(wb['Clients'].iter_rows(values_only=True))
A_head, A = A_rows[0], [dict(zip(A_rows[0], r)) for r in A_rows[1:] if any(r)]
_pc = collections.defaultdict(collections.Counter)
for _raw in [r['customer_address_geographic_address'] for r in Z] + [r['job_address_geographic_address'] for r in J]:
    for _m in re.finditer(r'(?:^|,)\s*(\d{4})\s+([^,\d]+?)\s*(?=,|$)', _raw or ''):
        _pc[fold(_m.group(2))][_m.group(1)] += 1
for _r in A:
    if _r.get('Code Postal') and _r.get('Ville'):
        _pc[fold(str(_r['Ville']))][str(_r['Code Postal']).strip()] += 1
CITY_PC = {k: v.most_common(1)[0][0] for k, v in _pc.items()}
counts['zenbooker_fiches'] = len(Z)
counts['accountable_fiches'] = len(A)
counts['zenbooker_prestations'] = len(J)


class Rec:
    """Une fiche source (Zenbooker, Accountable ou client trouvé seulement dans une prestation)."""
    def __init__(self, src, ident, name, email, phone_raw, addr=None, created=None):
        self.src, self.ident, self.name = src, ident, nice(name)
        self.email, note = norm_email(email)
        if note:
            report['Corrections'].append([src, self.name, note])
        if is_fake_email(self.email) and not re.search(r'test', self.email.split('@')[0]):
            report['Corrections'].append([src, self.name, f'faux e-mail retiré : {self.email}'])
            self.email = ''
        country = addr['country'] if addr else 'BE'
        self.phone, self.phone_shown = norm_phone(phone_raw, country if country in ('BE', 'FR', 'LU', 'NL', 'DE') else 'BE')
        if clean(phone_raw) and not self.phone:
            report['Corrections'].append([src, self.name, f'téléphone illisible écarté : {clean(phone_raw)}'])
        self.addr, self.created = addr, created
        self.company, self.vat, self.billing_addr, self.billing_email, self.acc_type = None, None, None, None, None


# --- Zenbooker
recs = []
dropped = []
for r in Z:
    addr = apply_apt(parse_geo(r['customer_address_geographic_address']), r['customer_apt_floor_text'])
    if clean(r['customer_address_geographic_address']) and not addr:
        report['Corrections'].append(['Zenbooker', nice(r['customer_name_text']), f"adresse non reconnue : {clean(r['customer_address_geographic_address'])}"])
    rec = Rec('Zenbooker', r['_id'], r['customer_name_text'], r['customer_email_text'], r['customer_phone_text'], addr,
              parse_zb_date(r['Created Date']))
    raw_email = clean(r['customer_email_text']).lower()
    reason = None
    if is_internal_email(rec.email) or (raw_email and raw_email in INTERNAL_EMAILS):
        reason = 'adresse interne Keepnew'
    elif TEST_NAME.search(rec.name or '') or (rec.email and re.search(r'test', rec.email.split('@')[0])):
        reason = 'fiche de test'
    elif fold(rec.name) in OWNER_NAMES:
        reason = 'fiche du gérant (essais)'
    if not reason and not rec.email and not rec.phone:
        reason = 'ni e-mail ni téléphone'
    if reason:
        dropped.append(['Zenbooker', rec.name, rec.email or raw_email, rec.phone_shown, reason])
        continue
    recs.append(rec)

# --- Accountable (onglet Clients uniquement)
acc_recs = []
for r in A:
    street_raw = clean(str(r.get('Rue Et Numéro') or ''))
    addr = None
    if street_raw and r.get('Code Postal') and r.get('Ville'):
        street, number, box = split_street(street_raw)
        addr = {'street': street[:255], 'number': number, 'box': box, 'postal_code': clean(str(r['Code Postal'])),
                'city': nice(str(r['Ville']))[:120], 'country': (str(r.get('Pays') or 'be')).upper()[:2],
                'access_notes': None}
    rec = Rec('Accountable', None, str(r.get('Nom Du Client') or ''), str(r.get('E-mail') or ''), '', None)
    rec.billing_addr = addr
    rec.acc_type = r.get('Type De Client')
    vat = re.sub(r'[^A-Z0-9]', '', str(r.get('Numéro De TVA') or '').upper())
    rec.vat = vat or None
    if rec.acc_type == 'business' or rec.vat:
        rec.company = rec.name
    if is_internal_email(rec.email) or TEST_NAME.search(rec.name or ''):
        dropped.append(['Accountable', rec.name, rec.email, '', 'interne ou test'])
        continue
    acc_recs.append(rec)

# ---------------------------------------------------------------- dédoublonnage
parent = {}


def find(x):
    while parent.setdefault(x, x) != x:
        parent[x] = parent[parent[x]]
        x = parent[x]
    return x


def union(a, b):
    ra, rb = find(a), find(b)
    if ra != rb:
        parent[rb] = ra


all_recs = recs[:]
for i, r in enumerate(all_recs):
    find(i)
by_email = {}
for i, r in enumerate(all_recs):
    if r.email:
        if r.email in by_email:
            union(by_email[r.email], i)
        else:
            by_email[r.email] = i
by_phone = collections.defaultdict(list)
for i, r in enumerate(all_recs):
    if r.phone:
        by_phone[r.phone].append(i)
possible = []
for ph, idx in by_phone.items():
    for j in idx[1:]:
        a, b = all_recs[idx[0]], all_recs[j]
        if find(idx[0]) == find(j):
            continue
        if not a.email or not b.email or names_compatible(a.name, b.name):
            union(idx[0], j)
            report['Fusions'].append(['même téléphone', a.name, a.email, b.name, b.email, a.phone_shown])
        else:
            possible.append(['même téléphone, noms différents', a.name, a.email, b.name, b.email, a.phone_shown])

clusters = collections.defaultdict(list)
for i in range(len(all_recs)):
    clusters[find(i)].append(i)

# Fiches fusionnées par e-mail (pour le rapport)
for root, idx in clusters.items():
    emails = {all_recs[i].email for i in idx if all_recs[i].email}
    if len(idx) > 1 and len(emails) == 1:
        names = sorted({all_recs[i].name for i in idx})
        report['Fusions'].append(['même e-mail', ' / '.join(names), next(iter(emails)), f'{len(idx)} fiches Zenbooker', '', ''])


class Cust:
    def __init__(self, members):
        self.members = members
        self.emails = []
        for m in members:
            if m.email and m.email not in self.emails:
                self.emails.append(m.email)
        self.email = self.emails[0] if self.emails else ''
        self.phone, self.phone_shown = next(((m.phone, m.phone_shown) for m in members if m.phone), ('', ''))
        names = sorted((m.name for m in members if m.name), key=lambda n: (-len(n.split()), n))
        self.name = names[0] if names else ''
        self.company, self.vat, self.billing_email, self.billing_addr = None, None, None, None
        self.addresses = []      # adresses de prestation (dict)
        self.created = min((m.created for m in members if m.created), default=None)
        self.jobs = []
        self.in_accountable = False

    def add_addr(self, a):
        if not a:
            return None
        k = addr_key(a)
        for x in self.addresses:
            if addr_key(x) == k:
                if a.get('access_notes') and not x.get('access_notes'):
                    x['access_notes'] = a['access_notes']
                if a.get('box') and not x.get('box'):
                    x['box'] = a['box']
                return x
        self.addresses.append(dict(a))
        return self.addresses[-1]


customers = []
email_to_cust, phone_to_cust, name_to_cust = {}, {}, collections.defaultdict(list)
for root, idx in clusters.items():
    members = sorted((all_recs[i] for i in idx), key=lambda m: m.created or TODAY)
    c = Cust(members)
    for m in reversed(members):   # la plus récente d'abord
        c.add_addr(m.addr)
    customers.append(c)
for c in customers:
    for e in c.emails:
        email_to_cust[e] = c
    for m in c.members:
        if m.phone:
            phone_to_cust.setdefault(m.phone, c)
    if c.name:
        name_to_cust[name_key(c.name)].append(c)
    if len(c.emails) > 1:
        report['Fusions'].append(['plusieurs e-mails (le 1er est gardé)', c.name, ' ; '.join(c.emails), '', '', c.phone_shown])

# --- rattacher Accountable
for a in acc_recs:
    c = email_to_cust.get(a.email) if a.email else None
    how = 'même e-mail'
    if c is None:
        cands = name_to_cust.get(name_key(a.name), [])
        if len(cands) == 1:
            c, how = cands[0], 'même nom'
    if c is None:
        if not a.email:
            dropped.append(['Accountable', a.name, '', '', 'sans e-mail et introuvable dans Zenbooker'])
            continue
        c = Cust([a])
        c.name = a.name if not a.company else ''
        customers.append(c)
        email_to_cust[a.email] = c
        how = 'nouvelle fiche (seulement dans Accountable)'
    else:
        report['Fusions'].append([f'Accountable ↔ Zenbooker ({how})', a.name, a.email, c.name, c.email, c.phone_shown])
    c.in_accountable = True
    if a.company:
        c.company = a.company
    if a.vat:
        c.vat = a.vat
    if a.billing_addr:
        c.billing_addr = a.billing_addr
    if a.email and c.email and a.email != c.email:
        c.billing_email = a.email
    elif a.email and not c.email:
        c.email = a.email
        c.emails.insert(0, a.email)
    counts['accountable_' + how.split(' (')[0]] += 1

# ---------------------------------------------------------------- prestations
INTERNAL_JOB = re.compile(
    r'^(rdv perso|rdv|rdv important|blocage.*|bloque.*|off.*|conference.*|avocat|vetérinaire|veterinaire|ct|ct venir.*|'
    r'audition police|organisation.*|atelier|pellet|wait|compteur resa|rdv comptable|rdv securex|visite produit.*|'
    r'recuperation materiel|recuperation nouvelle camionette|depot camionnette.*|pneus.*|changement des pneus.*|rdv fiat|'
    r'fiat camionette|demenagement.*|out chauffagiste.*|rdv octograf.*|rdv auto securite|par choc kangoo|'
    r'camionette chez enclin.*|maintenance covering camionette|nettoyage de notre camionnette.*|nettoyage matos.*|'
    r'nettoyage atelier|journee bloquee.*|rdv medecin.*|fin de prestation)$')


def internal_job(text):
    t = re.sub(r'[^a-z0-9 \-:+]', '', fold(text)).strip()
    t = re.sub(r'\s+', ' ', t)
    return bool(INTERNAL_JOB.match(t))


def map_service(text):
    t = fold(text)
    var = None
    if re.search(r'\babo(nnement)?\b', t):
        return 'keepnew-voiture-interieur-exterieur', None, True
    if re.search(r'camping|caravane|fourgon amenage', t):
        return 'keepnew-camping-car', None, False
    if re.search(r'polissage|polish|ceramique|ceram\b|correction(?!.*canap)', t) and 'canap' not in t:
        return ('keepnew-polissage-ceramique' if 'ceram' in t else 'keepnew-polissage-cire'), None, False
    if re.search(r'terrass?e', t):
        return 'keepnew-terrasse', None, False
    if re.search(r'canap|fauteuil|chaise|sofa|banc|escalier|pouf', t) and not re.search(r'^voiture|remise a neuf', t):
        if re.search(r'1 a 3', t):
            var = 'places_1_3'
        elif re.search(r'4 ?-?5|4 places|5 places et', t):
            var = 'places_4_5'
        elif re.search(r'6 ?- ?8', t):
            var = 'places_6_8'
        elif re.search(r'8\+', t):
            var = 'places_8_plus'
        return 'keepnew-canape', var, False
    if re.search(r'matel|\blit\b', t):
        var = 'matelas_2p' if '2.p' in t or '2 p' in t else ('matelas_1p' if '1 p' in t else None)
        return 'keepnew-matelas-domicile', var, False
    if re.search(r'remise a neuf|renovation', t):
        if re.search(r'interieur\s*(&|/|et)?\s*exterieur|complete|sur mesure|moto|kangoo|ozone|vito', t):
            return 'keepnew-voiture-renovation-complete', None, False
        return 'keepnew-voiture-renovation-interieur', None, False
    if re.search(r'shampou?in|siege', t):
        return 'keepnew-voiture-shampoing-sieges', None, False
    if re.search(r'tapis', t) and not re.search(r'voiture', t):
        return None, None, False
    if re.search(r'voiture|vehicule|interieur|exterieur|\bkia\b|\bvn\b|int/ext|suv|camion|full|ciel de toit|'
                 r'\d voitures|une voiture|master|transporter', t):
        return 'keepnew-voiture-interieur-exterieur', None, False
    return None, None, False


def crew(raw):
    """Prénoms des équipiers d'une prestation, sans doublon, et ce qui n'a pas été reconnu."""
    names, unknown = [], []
    for part in (clean(x) for x in re.split(r'[,;]', raw or '')):
        if not part:
            continue
        if re.fullmatch(r'\d{10,}x\d+', part):
            if part not in CREW:
                unknown.append(part)
                continue
            part = CREW[part]
        first = nice(part).split(' ')[0]
        first = next((v for k, v in GIVE.items() if fold(k) == fold(first)), first)
        if first not in names:
            names.append(first)
    return names, unknown


def link_job(r):
    email, _ = norm_email(r['customer_email_text'])
    if is_fake_email(email):
        email = ''
    if email and email in email_to_cust:
        return email_to_cust[email], email
    phone, _ = norm_phone(r['customer_phone_text'])
    if phone and phone in phone_to_cust:
        return phone_to_cust[phone], email
    cands = name_to_cust.get(name_key(r['customer_name_text']), []) if clean(r['customer_name_text']) else []
    if len(cands) == 1:
        return cands[0], email
    return None, email


dropped_emails = {d[2] for d in dropped if d[2]}
jobs_out, future_abo, unknown_services = [], [], collections.Counter()
unknown_crew = collections.defaultdict(list)   # identifiant -> rendez-vous
for r in J:
    text = clean(r['service_selected_text'])
    start = parse_zb_date(r['start_time_for_full_cal_date'])
    raw_email = clean(r['customer_email_text']).lower()
    if not start:
        counts['prestations_sans_date'] += 1
        continue
    if clean(r.get('cancel_boolean')).lower() == 'true' or 'cancel' in clean(r.get('live_status_text')).lower():
        counts['prestations_annulees_ecartees'] += 1
        report['Prestations écartées'].append([start.strftime('%d/%m/%Y'), text, nice(r['customer_name_text']), 'annulée dans Zenbooker'])
        continue
    if internal_job(text):
        counts['prestations_internes_ecartees'] += 1
        report['Prestations écartées'].append([start.strftime('%d/%m/%Y'), text, nice(r['customer_name_text']), 'rendez-vous interne ou blocage'])
        continue
    if is_internal_email(norm_email(raw_email)[0]) or raw_email in INTERNAL_EMAILS:
        counts['prestations_internes_ecartees'] += 1
        report['Prestations écartées'].append([start.strftime('%d/%m/%Y'), text, nice(r['customer_name_text']), 'client interne Keepnew'])
        continue
    c, email = link_job(r)
    if c is None:
        if norm_email(raw_email)[0] in dropped_emails or TEST_NAME.search(r['customer_name_text'] or ''):
            counts['prestations_de_fiches_ecartees'] += 1
            report['Prestations écartées'].append([start.strftime('%d/%m/%Y'), text, nice(r['customer_name_text']), 'client de test ou écarté'])
            continue
        addr = apply_apt(parse_geo(r['job_address_geographic_address']), r['appartment_unit_floor_number_text'])
        rec = Rec('Prestation', r['_id'], r['customer_name_text'], r['customer_email_text'], r['customer_phone_text'], addr, start)
        if not rec.email and not rec.phone:
            counts['prestations_sans_client'] += 1
            report['Prestations écartées'].append([start.strftime('%d/%m/%Y'), text, rec.name, 'aucun client identifiable'])
            continue
        c = Cust([rec])
        c.add_addr(addr)
        customers.append(c)
        if rec.email:
            email_to_cust[rec.email] = c
        if rec.phone:
            phone_to_cust[rec.phone] = c
        if c.name:
            name_to_cust[name_key(c.name)].append(c)
        counts['clients_crees_depuis_prestations'] += 1
    slug, variant, is_abo = map_service(text)
    future = start >= TODAY
    is_abo = is_abo or bool(future and r.get('recurring'))
    if future and is_abo:
        # Passage d'abonnement ou rendez-vous répétitif encore à venir : encodé à la main dans la
        # plateforme. Le SQL ne l'importe que s'il est déjà passé au moment de l'import.
        future_abo.append([start.strftime('%d/%m/%Y %H:%M'), c.name or c.company or '', c.email, text, r['price_number']])
        counts['futurs_abonnements_exclus'] += 1
    if slug is None:
        unknown_services[text] += 1
    workshop = clean(r['in_store_job_boolean']).lower() == 'true'
    addr = None
    if not workshop:
        addr = c.add_addr(apply_apt(parse_geo(r['job_address_geographic_address']), r['appartment_unit_floor_number_text']))
        if addr is None and c.addresses:
            addr = c.addresses[0]
    try:
        dur = int(float(r['service_duration_inseconds_number'] or 0)) // 60
    except ValueError:
        dur = 0
    if dur <= 0:
        try:
            dur = int(float(r['logged_work_duration_seconds_number'] or 0)) // 60
        except ValueError:
            dur = 0
    dur = max(30, min(dur or 120, 600))
    try:
        total = round(float(r['price_number'] or 0) * 100)
    except ValueError:
        total = 0
    paid = clean(r['invoice_fully_paid_boolean']).lower() == 'true'
    team, unknown = crew(r.get('assigned_crew_list_list_custom_crew'))
    for u in unknown:
        unknown_crew[u].append([start, c.name or c.company or '', text])
    if future and not is_abo:
        who = team[0] if team else 'sans technicien'
        counts['a_venir_' + who] += 1
        if len(team) > 1:
            report['À venir à deux'].append([start.strftime('%d/%m/%Y %H:%M'), c.name or c.company or '', text, team[0], ', '.join(team[1:])])
    job = {'jid': clean(r['job_random_id_text']), 'zb_id': r['_id'], 'start': start,
           'dur': dur, 'total': max(total, 0), 'text': text[:255], 'slug': slug, 'variant': variant, 'workshop': workshop,
           'addr': addr, 'future': future, 'paid': paid, 'abo': is_abo, 'crew': team,
           'notes': r.get('job_notes', ''), 'details': r.get('job_details', '') if future else ''}
    c.jobs.append(job)
    jobs_out.append((c, job))
    if not (future and is_abo):
        counts['prestations_futures' if future else 'prestations_passees'] += 1

# Rendez-vous récurrents à 0 € encore à venir (au moins 3 pour un même client) :
# passages couverts par un forfait, à encoder dans la plateforme comme les abonnements.
zero_future = collections.Counter(id(c) for c, j in jobs_out if j['future'] and not j['abo'] and j['total'] == 0)
for c, j in jobs_out:
    if j['future'] and not j['abo'] and j['total'] == 0 and zero_future[id(c)] >= 3:
        j['abo'] = True
        future_abo.append([j['start'].strftime('%d/%m/%Y %H:%M'), c.name or c.company or '', c.email, j['text'] + ' (0 €, récurrent)', '0'])
        counts['futurs_abonnements_exclus'] += 1
        counts['prestations_futures'] -= 1
        counts['a_venir_' + (j['crew'][0] if j['crew'] else 'sans technicien')] -= 1

# ---------------------------------------------------------------- B2B, désinscription
for c in customers:
    m_company = next((m.name for m in c.members if m.name and LEGAL.search(m.name)), None)
    if not c.company and m_company:
        c.company = m_company
    if c.company and c.name and name_key(c.name) == name_key(c.company):
        c.name = ''
    c.type = 'b2b' if (c.company or c.vat) else 'b2c'
    c.buyer = bool(c.jobs) or c.in_accountable
    if not c.created:
        c.created = min((j['start'] for j in c.jobs), default=None)

# Clé unique pour retrouver chaque client dans le SQL : e-mail, sinon téléphone
seen_keys = {}
final = []
for c in customers:
    if not c.email and not c.phone:
        dropped.append([c.members[0].src, c.name or c.company, '', '', 'ni e-mail ni téléphone'])
        continue
    key = ('e', c.email) if c.email else ('p', c.phone_shown)
    if key in seen_keys:
        other = seen_keys[key]
        other.jobs += c.jobs
        other.in_accountable |= c.in_accountable
        other.buyer |= c.buyer
        for a in c.addresses:
            other.add_addr(a)
        report['Fusions'].append(['même clé (fusion tardive)', c.name, c.email, other.name, other.email, c.phone_shown])
        continue
    seen_keys[key] = c
    final.append(c)
customers = final

# Doublons possibles restants : même nom, e-mails différents
by_name = collections.defaultdict(list)
for c in customers:
    if c.name and len(c.name.split()) >= 2:
        by_name[name_key(c.name)].append(c)
for k, cs in by_name.items():
    if len(cs) > 1:
        possible.append(['même nom, e-mails différents', cs[0].name, cs[0].email, cs[1].name, cs[1].email,
                         ' / '.join(x.phone_shown for x in cs[:2] if x.phone_shown)])
report['Doublons possibles'] = possible

# ---------------------------------------------------------------- positions officielles
SHORT = {'r': 'rue', 'av': 'avenue', 'ave': 'avenue', 'bd': 'boulevard', 'bld': 'boulevard', 'bvd': 'boulevard', 'blvd': 'boulevard',
         'ch': 'chaussee', 'chee': 'chaussee', 'rte': 'route', 'pl': 'place', 'imp': 'impasse', 'all': 'allee',
         'st': 'saint', 'ste': 'sainte', 'dr': 'docteur', 'gal': 'general'}


def street_key(v):
    """Même écriture que Keepnew\\Geo\\StreetPoints::normalize."""
    return ' '.join(SHORT.get(x, x) for x in re.split(r'[^a-z0-9]+', fold(v)) if x)


def house_key(v):
    m = re.match(r'\s*(\d+)\s*([a-z]?)\b', fold(v or ''))
    return m.group(1) + m.group(2) if m else ''


def place_addresses():
    """Position de la maison dans le registre officiel, sinon rien : la plateforme la cherchera au besoin."""
    todo = [a for c in customers for a in c.addresses + ([c.billing_addr] if c.billing_addr else [])]
    wanted = {(a['postal_code'], street_key(a['street'])) for a in todo if a['country'] == 'BE'}
    codes, houses = {w[0] for w in wanted}, {}
    if BEST:
        with open(BEST, encoding='utf-8-sig') as f:
            for r in csv.reader(f):
                if r[11] in codes and (r[11], k := street_key(r[16] or r[15] or r[17])) in wanted:
                    n, lat, lng = house_key(r[6]), float(r[2]), float(r[3])
                    if not (49.4 < lat < 51.6 and 2.5 < lng < 6.5):
                        continue   # quelques lignes du registre sont hors de Belgique
                    for x in {n, re.sub(r'\D', '', n)}:
                        old = houses.setdefault((r[11], k, x), (lat, lng))
                        # Même rue et même numéro à deux endroits du code postal : on ne tranche pas.
                        if old and max(abs(old[0] - lat), abs(old[1] - lng)) > 0.005:
                            houses[(r[11], k, x)] = None
    for a in todo:
        n = house_key(a.get('number'))
        k = (a['postal_code'], street_key(a['street']))
        a['pos'] = houses.get(k + (n,)) or houses.get(k + (re.sub(r'\D', '', n),)) if n else None
        counts['adresses_placees' if a['pos'] else 'adresses_sans_position'] += 1


place_addresses()


# ---------------------------------------------------------------- SQL
def q(v):
    if v is None:
        return 'NULL'
    if isinstance(v, bool):
        return '1' if v else '0'
    if isinstance(v, (int, float)):
        return str(v)
    return "'" + str(v).replace('\\', '\\\\').replace("'", "''") + "'"


def cust_cond(c, alias='c'):
    if c.email:
        return f"{alias}.email = {q(c.email)}"
    return f"{alias}.email = '' AND {alias}.phone = {q(c.phone_shown)}"


def cust_id(c):
    return f"(SELECT c.id FROM customers c WHERE {cust_cond(c)} ORDER BY c.id LIMIT 1)"


def addr_id(c, a):
    return (f"(SELECT a.id FROM addresses a WHERE a.customer_id = {cust_id(c)} AND a.street = {q(a['street'])} "
            f"AND a.number <=> {q(a['number'])} AND a.postal_code = {q(a['postal_code'])} "
            f"AND a.label <=> {q(a.get('label'))} ORDER BY a.id LIMIT 1)")


now_utc = dt.datetime.now(UTC).strftime('%Y-%m-%d %H:%M:%S')
lines = []
w = lines.append
w('-- Keepnew Booking : reprise des clients Zenbooker + Accountable et de l\'historique des prestations')
w(f'-- Généré le {TODAY.strftime("%d/%m/%Y")}. Rejouable : un client, une adresse ou une commande déjà présents ne sont pas recréés.')
w('-- Prestations déjà passées au moment de l\'import : référence ZH-…, terminées, jamais refacturées.')
w('-- Prestations à venir : référence ZB-…, confirmées, avec leur technicien. Passages d\'abonnement à venir : non importés.')
w('-- À importer APRÈS les migrations 001 à 044 (le catalogue et les fiches des techniciens doivent être en place).')
w('SET NAMES utf8mb4;')
w('START TRANSACTION;')
w('')
w('-- 1. Clients')
for c in customers:
    first, last = split_name(c.name) if c.name else ('', '')
    unsub = None if c.buyer else now_utc
    created = utc(c.created) if c.created else now_utc
    cols = ('type', 'first_name', 'last_name', 'company_name', 'vat_number', 'billing_email', 'email', 'phone',
            'unsubscribed_at', 'past_client', 'created_at')
    # Déjà facturé dans Accountable : un vrai client, même sans prestation importée.
    vals = (c.type, first or None, last or None, (c.company or None) and c.company[:190], c.vat, c.billing_email,
            c.email, c.phone_shown or None, unsub, bool(c.in_accountable), created)
    exists = f"SELECT 1 FROM customers c WHERE {cust_cond(c)}"
    w(f"INSERT INTO customers ({', '.join(cols)}) SELECT {', '.join(q(v) for v in vals)} FROM DUAL WHERE NOT EXISTS ({exists});")
counts['clients_importes'] = len(customers)
counts['clients_desinscrits_sans_achat'] = sum(1 for c in customers if not c.buyer)
counts['clients_b2b'] = sum(1 for c in customers if c.type == 'b2b')

w('')
w('-- 2. Adresses (prestation, puis facturation)')
n_addr = 0
for c in customers:
    todo = [dict(a, label=None) for a in c.addresses]
    if c.billing_addr:
        todo.append(dict(c.billing_addr, label='Facturation'))
    for a in todo:
        lat, lng = a.get('pos') or (None, None)
        cols = ('customer_id', 'label', 'street', 'number', 'box', 'postal_code', 'city', 'country', 'access_notes', 'lat', 'lng')
        vals = [q(a['label']), q(a['street']), q(a['number']), q(a.get('box')), q(a['postal_code']), q(a['city']),
                q(a['country']), q(a.get('access_notes')), q(lat), q(lng)]
        w(f"INSERT INTO addresses ({', '.join(cols)}) SELECT c.id, {', '.join(vals)} FROM customers c "
          f"WHERE {cust_cond(c)} AND NOT EXISTS (SELECT 1 FROM addresses a WHERE a.customer_id = c.id "
          f"AND a.street = {q(a['street'])} AND a.number <=> {q(a['number'])} AND a.postal_code = {q(a['postal_code'])} "
          f"AND a.label <=> {q(a['label'])}) ORDER BY c.id LIMIT 1;")
        n_addr += 1
counts['adresses'] = n_addr
w("UPDATE customers c JOIN addresses a ON a.customer_id = c.id AND a.label = 'Facturation' "
  "SET c.billing_address_id = a.id WHERE c.billing_address_id IS NULL;")

w('')
w('-- 3. Prestations (commande + passage + ligne)')
source = json.dumps({'import': 'zenbooker'})
for c, j in jobs_out:
    total = j['total']
    sub = round(total / 1.21)
    vat = total - sub
    start = j['start']
    end = start + dt.timedelta(minutes=j['dur'])
    # Passé ou à venir se décide AU MOMENT DE L'IMPORT : une prestation faite dans
    # Zenbooker entre l'export et l'import arrive terminée (ZH-, jamais refacturée).
    past = f"{q(utc(start))} < UTC_TIMESTAMP()"
    refs = f"({q('ZH-' + j['jid'])}, {q('ZB-' + j['jid'])})"
    ref = f"CONCAT(IF({past}, 'ZH-', 'ZB-'), {q(j['jid'])})"
    status = f"IF({past}, 'completed', 'confirmed')"
    jstatus = f"IF({past}, 'completed', 'scheduled')"
    pay = q('not_required') if total == 0 else f"IF({past}, 'paid', 'pending')"
    token = f"IF({past}, NULL, {q(secrets.token_hex(24))})"
    only_past = f" AND {past}" if j['abo'] and j['future'] else ''
    mode = 'workshop' if j['workshop'] else 'onsite'
    a_sql = addr_id(c, dict(j['addr'], label=None)) if j['addr'] else 'NULL'
    notes = f"Importé de Zenbooker (prestation {j['jid']})" + (f". Aussi avec {', '.join(j['crew'][1:])}." if len(j['crew']) > 1 else '')
    notes = '\n'.join(x for x in (j['details'], j['notes'][:1000], notes) if x)
    tech = (f"(SELECT t.id FROM technicians t WHERE t.first_name = {q(j['crew'][0])} AND t.is_active = 1 ORDER BY t.id LIMIT 1)"
            if j['crew'] else 'NULL')
    b_cols = ('reference', 'customer_id', 'address_id', 'booking_mode', 'status', 'payment_status', 'subtotal_cents',
              'vat_cents', 'total_cents', 'vat_rate_bp', 'total_duration_min', 'manage_token', 'notes', 'source', 'created_at')
    b_vals = [ref, 'c.id', a_sql, q('instant'), status, pay, q(sub), q(vat), q(total), '2100', q(j['dur']),
              token, q(notes), q(source), q(utc(start))]
    w(f"INSERT INTO bookings ({', '.join(b_cols)}) SELECT {', '.join(b_vals)} FROM customers c WHERE {cust_cond(c)}{only_past} "
      f"AND NOT EXISTS (SELECT 1 FROM bookings x WHERE x.reference IN {refs}) ORDER BY c.id LIMIT 1;")
    arr_to = start + dt.timedelta(minutes=120)
    j_cols = ('booking_id', 'mode', 'location_id', 'technician_id', 'address_id', 'scheduled_start', 'scheduled_end', 'arrival_from',
              'arrival_to', 'active_duration_min', 'occupancy_duration_min', 'status', 'sequence_no')
    loc = '(SELECT l.id FROM locations l ORDER BY l.id LIMIT 1)' if j['workshop'] else 'NULL'
    j_vals = ['b.id', q(mode), loc, tech, 'NULL' if j['workshop'] else 'b.address_id', q(utc(start)), q(utc(end)), q(utc(start)),
              q(utc(arr_to)), q(j['dur']), q(j['dur']), jstatus, '1']
    w(f"INSERT INTO jobs ({', '.join(j_cols)}) SELECT {', '.join(j_vals)} FROM bookings b WHERE b.reference IN {refs} "
      f"AND NOT EXISTS (SELECT 1 FROM jobs x WHERE x.booking_id = b.id);")
    svc = f"(SELECT s.id FROM services s WHERE s.slug = {q(j['slug'])} LIMIT 1)" if j['slug'] else 'NULL'
    var = (f"(SELECT v.id FROM service_variants v JOIN services s ON s.id = v.service_id WHERE s.slug = {q(j['slug'])} "
           f"AND v.code = {q(j['variant'])} LIMIT 1)") if j['slug'] and j['variant'] else 'NULL'
    cfg = json.dumps({'import': 'zenbooker', 'zenbooker_service': j['text']}, ensure_ascii=False)
    i_cols = ('booking_id', 'job_id', 'service_id', 'variant_id', 'mode', 'quantity', 'unit_price_cents', 'unit_duration_min',
              'line_total_cents', 'label_snapshot', 'config_snapshot')
    i_vals = ['b.id', 'j.id', svc, var, q(mode), '1', q(sub), q(j['dur']), q(sub), q(j['text']), q(cfg)]   # lignes en HTVA
    w(f"INSERT INTO booking_items ({', '.join(i_cols)}) SELECT {', '.join(i_vals)} FROM bookings b "
      f"JOIN jobs j ON j.booking_id = b.id WHERE b.reference IN {refs} "
      f"AND NOT EXISTS (SELECT 1 FROM booking_items x WHERE x.booking_id = b.id) LIMIT 1;")
w('')
w('-- 4. Eau et électricité : déjà demandées dans Zenbooker, donc « Oui » pour les véhicules à domicile à venir.')
w("UPDATE bookings b JOIN booking_items i ON i.booking_id = b.id AND i.mode = 'onsite' JOIN services s ON s.id = i.service_id AND s.needs_utilities = 1 "
  "SET b.utilities_at = UTC_TIMESTAMP(), b.utilities_by = 'office' WHERE b.reference LIKE 'ZB-%' AND b.utilities_at IS NULL AND b.utilities_by IS NULL;")
w('')
w('-- 5. Le planning repris est déjà connu : pas une notification par rendez-vous sur les téléphones.')
w("INSERT IGNORE INTO push_job_state (job_id, technician_id, scheduled_start) SELECT j.id, j.technician_id, j.scheduled_start FROM jobs j "
  "JOIN bookings b ON b.id = j.booking_id WHERE b.reference LIKE 'ZB-%' AND j.status = 'scheduled' AND j.technician_id IS NOT NULL "
  "AND j.scheduled_start > UTC_TIMESTAMP();")
w('')
w('COMMIT;')
w('')
w('-- Contrôle : ce tableau s\'affiche à la fin de l\'import.')
w("SELECT 'Clients' AS `Contrôle`, COUNT(*) AS `Nombre` FROM customers "
  "UNION ALL SELECT 'Prestations passées', COUNT(*) FROM bookings WHERE reference LIKE 'ZH-%' "
  "UNION ALL SELECT 'Rendez-vous à venir', COUNT(*) FROM bookings WHERE reference LIKE 'ZB-%' "
  "UNION ALL SELECT CONCAT('  dont ', COALESCE(t.first_name, 'SANS TECHNICIEN')), COUNT(*) FROM jobs j JOIN bookings b ON b.id = j.booking_id "
  "LEFT JOIN technicians t ON t.id = j.technician_id WHERE b.reference LIKE 'ZB-%' GROUP BY t.id, t.first_name;")

os.makedirs(OUT, exist_ok=True)
with open(os.path.join(OUT, 'import-clients-zenbooker.sql'), 'w', encoding='utf-8') as f:
    f.write('\n'.join(lines) + '\n')

# ---------------------------------------------------------------- classeur de contrôle
# Base de l'application de suivi (facultative) : ce qui reste sur chaque abonnement, à encoder à la main.
suivi = os.path.join(SRC, 'suivi.sqlite')
if os.path.isfile(suivi):
    db = sqlite3.connect(f'file:{suivi}?mode=ro', uri=True)
    for nom, total, prix, debit, last in db.execute(
            'SELECT c.nom, a.nettoyages_total, a.prix_total, (SELECT COALESCE(SUM(p.nettoyages_debites), 0) FROM abonnement_passages p '
            'WHERE p.abonnement_id = a.id), (SELECT MAX(p.date) FROM abonnement_passages p WHERE p.abonnement_id = a.id) '
            'FROM abonnements a JOIN clients c ON c.id = a.client_id WHERE a.active = 1 ORDER BY c.nom'):
        report['Abonnements à encoder'].append([nom, total, prix, debit, total - debit, last])
    counts['abonnements_a_encoder'] = len(report['Abonnements à encoder'])
report['Écartés'] = dropped
report['Répétitifs à venir exclus'] = sorted(future_abo)
report['Prestations non reconnues'] = [[t, n] for t, n in unknown_services.most_common()]
report['Équipiers à identifier'] = [
    [u, len(v), sum(1 for x in v if x[0] >= TODAY)] + [f"{x[0].strftime('%d/%m/%Y %H:%M')} {x[1]}" for x in sorted(v, key=lambda x: x[0], reverse=True)[:3]]
    for u, v in sorted(unknown_crew.items(), key=lambda t: -len(t[1]))]
heads = {
    'Équipiers à identifier': ['Identifiant Zenbooker', 'Rendez-vous', 'dont à venir', 'Exemple', 'Exemple', 'Exemple'],
    'Abonnements à encoder': ['Client', 'Nettoyages achetés', 'Prix total', 'Déjà faits', 'Restants', 'Dernier passage'],
    'À venir à deux': ['Date', 'Client', 'Prestation', 'Au planning de', 'Aussi avec'],
    'Écartés': ['Source', 'Nom', 'E-mail', 'Téléphone', 'Raison'],
    'Fusions': ['Règle', 'Fiche A', 'E-mail A', 'Fiche B', 'E-mail B', 'Téléphone'],
    'Doublons possibles': ['Pourquoi', 'Fiche A', 'E-mail A', 'Fiche B', 'E-mail B', 'Téléphone'],
    'Corrections': ['Source', 'Nom', 'Correction'],
    'Répétitifs à venir exclus': ['Date', 'Client', 'E-mail', 'Prestation Zenbooker', 'Prix'],
    'Prestations non reconnues': ['Intitulé Zenbooker (importé sans service du catalogue)', 'Nombre'],
    'Prestations écartées': ['Date', 'Intitulé', 'Client', 'Raison'],
}
out = openpyxl.Workbook()
ws = out.active
ws.title = 'Résumé'
for k, v in sorted(counts.items()):
    ws.append([k.replace('_', ' '), v])
for name in ['Abonnements à encoder', 'Équipiers à identifier', 'À venir à deux', 'Écartés', 'Fusions', 'Doublons possibles', 'Corrections', 'Répétitifs à venir exclus',
             'Prestations non reconnues', 'Prestations écartées']:
    s = out.create_sheet(name[:31])
    s.append(heads[name])
    for row in report[name]:
        s.append(row)
    for col in s.columns:
        s.column_dimensions[col[0].column_letter].width = min(60, max(12, max(len(str(c.value or '')) for c in col) + 2))
out.save(os.path.join(OUT, 'controle-import.xlsx'))

print(json.dumps(dict(sorted(counts.items())), ensure_ascii=False, indent=1))
print({k: len(v) for k, v in report.items()})

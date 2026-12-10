# Agent Instructions — Advans IT Solutions GmbH

## Git-Workflow
- Nie direkt auf `main` committen oder pushen. Jede Änderung über einen Feature-Branch + PR.
- Branch-Namen kurz & beschreibend: `fix/...`, `feat/...`, `docs/...`, `chore/...`.
- Den PR niemals selbst mergen — das macht der Maintainer.
- Vor dem Merge müssen alle Checks grün sein.
- Squash-Merge; Branch wird nach dem Merge gelöscht.
- **Review-Takt:** Review-Befunde sofort beheben und pushen, nicht auf die CI warten; rote Checks
  sofort auswerten und beheben. Unabhängige Reviews laufen mit mehreren Modellen; die
  Copilot-Runde unten bleibt Teil der Definition of Done.
- **Öffentliches Repository:** keine Kundendaten, Bestellnummern, Hostnamen, IP-Adressen,
  Site-spezifischen IDs, internen Prozessdetails oder Verweise auf private Repositories — weder in
  Code, Tests und Doku noch in Commit-Nachrichten, PR-Texten und Kommentaren.
- Write PRs, commit messages, and documentation (READMEs, skills) in **English** (this is a public repository); the agent instruction files `AGENTS.md`, `CLAUDE.md` and `copilot-instructions.md` are maintained in German.
- **Definition of Done für Copilot-Code-Reviews:** Ein PR mit Copilot-Code-Review ist erst
  **fertig**, wenn jeder Review-Kommentar behandelt ist (Fix committen/pushen **oder** mit
  begründetem Reply ablehnen, falls der Vorschlag nicht sinnvoll ist) — **inklusive** des
  eingeklappten **`Suppressed comments`**-Blocks im Review-**Body** (erscheint **nicht** in
  `reviewThreads`) — **alle** Review-Threads
  geschlossen (resolved) sind und eine erneut angeforderte Copilot-Runde keine neuen Punkte mehr
  findet. Nach jedem Fix-Push Copilot erneut anfordern. Gilt für Entwickler und Agenten. Ablauf:
  Review + Threads via `gh api repos/{owner}/{repo}/pulls/{pull_number}/reviews` und die GraphQL-Query `reviewThreads` holen; jeden offenen
  Thread behandeln; Fixes pushen; Threads mit der GraphQL-Mutation `resolveReviewThread`
  schließen; Copilot mit der GraphQL-Mutation
  `rerequestReviews(input:{pullRequestId, botIds:["BOT_kgDOCnlnWA"]})` erneut anfordern (lässt alle
  anderen angeforderten Reviewer unberührt; der REST-Aufruf `POST …/requested_reviewers` meldet
  Erfolg, startet aber keine neue Runde; die allererste Anforderung geht mit `requestReviews` und
  `union:true`); wiederholen, bis nichts mehr kommt.
- **Merge-Empfehlung ist Pflicht:** Die letzte Copilot-Übersicht auf dem aktuellen Kopf-Commit muss
  „🟢 Approval recommended“ lauten. „🔵 Needs a closer look“ oder „🟡 Changes recommended“ ist nie
  fertig, auch nicht mit 0 Funden, ohne „Previously missed“ und mit grüner CI: den genannten Grund
  beheben und Copilot erneut anfordern, bis 🟢 dasteht.
- **Copilot-Befund stoppt die CI** (verbindlich, wegen der Kosten): Meldet Copilot auf dem aktuellen Kopf einen Befund (🟡/🔴 oder ein offener Thread), werden sofort alle laufenden CI-Läufe dieses PR abgebrochen (`gh run cancel <id>` für jeden nicht abgeschlossenen Lauf des Kopf-SHA, ausser dem Copilot-Review-Lauf selbst). Den Befund sofort beheben, im Thread mit dem Fix-SHA antworten, den Thread schliessen und Copilot erneut anfordern. Die CI läuft erst mit dem Fix-Push wieder, abgebrochene Läufe nie neu starten, solange Befunde offen sind. Werden alle Befunde ohne Fix-Push abgelehnt (begründeter Reply), werden die abgebrochenen Läufe neu gestartet (`gh run rerun <id>`), sobald alle Threads geschlossen sind und Copilot auf demselben Kopf 🟢 zeigt. Fix gleich beim ersten Mal richtig: Randfälle durchdenken und vor dem Push testen. **Merge nur**, wenn auf demselben aktuellen Kopf die CI vollständig grün ist, Copilot 🟢 zeigt und kein Thread offen ist. Die Zahl der Review-Runden ist nicht begrenzt (Regel des Inhabers, 23.11.2026).
- **Kein Release vor dem Test wie von einem Menschen** (seit 21.10.2026). Der Merge auf `main`
  folgt der Definition oben. Der Release-Workflow (`release-*.yml`) bereitet nur den Release-PR
  vor und darf vorher laufen. Der Release-PR `release: <prefix> vX.Y.Z` wird erst gemergt, wenn
  das CI-Paket seines Kopfs auf einer Testinstallation (nie einer Produktivseite) positiv und
  negativ getestet ist: jedes seit dem letzten Release geänderte
  Formular, jede Funktion und jedes Layout, bei 1600 und 375 px. Negativ heisst jede Feldregel,
  Grenzwerte, Pflichtfelder, doppeltes Absenden, falsche und manipulierte Eingaben und
  Berechtigungen. Der Bericht kommt als Kommentar in den Release-PR, ohne Hostnamen und
  Kundendaten. Vor jedem Release zusätzlich ein Text-gegen-Code- und Sicherheitsaudit des ganzen
  Repos. Vor jedem Push prüft der Autor jeden geänderten Text gegen den Code. Sicherheitsrelevante
  Änderungen (Anmeldung, Registrierung, Passwort, Zurücksetzen, Lizenz, Zahlung, Datenschutz, 2FA)
  erhalten vor dem Merge ein zweites Review aus Angreifersicht. Massgeblich ist die intern
  gepflegte SSOT.
- **Kein Skill-/Instruktions-Drift.** `AGENTS.md`, `CLAUDE.md` und die intern gepflegte
  SSOT (Single Source of Truth) müssen konsistent bleiben und nur das Minimum
  tragen (kurze Zusammenfassungen plus Verweise, kein duplizierter voller Regelsatz). Jede AI,
  jeder Agent und jeder Entwickler hält diese Dateien schon während der Arbeit driftfrei —
  proaktiv, damit Drift gar nicht erst ins Review gelangt. Das Code-Review (inkl. Copilot) prüft
  die Instruktionsdateien im PR zusätzlich als Absicherung auf Drift.

## Commit-Konventionen
- **Identität von Entwicklern:** Committe unter deinem **eigenen** GitHub-Account — mit deinem
  Namen und deiner eigenen GitHub-No-Reply-Adresse (signiert und verifiziert;
  für Organisationsmitglieder gemäss internem Onboarding).
  - `git config user.name "<Dein Name>"`
  - `git config user.email "<deine eigene GitHub-No-Reply>"`
  - Deine No-Reply-Adresse findest du unter GitHub → Settings → Emails (Option „Keep my email
    addresses private“). Beide Formate sind gültig:
    `<username>@users.noreply.github.com` oder `<ID>+<username>@users.noreply.github.com`.
- **Maintainer und KI-Agenten in seinen Sitzungen** committen als
  `Advans IT Solutions GmbH <89843389+advansit@users.noreply.github.com>`.
- Niemals `@advans.ch`-Adressen verwenden — nutze deine No-Reply-Adresse. (Eine private E-Mail
  im Commit kann bei aktivierter „Block command line pushes that expose my email“ den Push
  ablehnen; die No-Reply-Adresse vermeidet das.)
- **Signing:** Jeder Commit eines PR muss verifiziert signiert sein (SSH- oder GPG-Schlüssel,
  der auf GitHub als Signing Key hinterlegt ist; die Commit-E-Mail muss zu diesem Key passen;
  `git commit -S`). Scheitert das Signieren: anhalten und melden, nie unsigniert committen. Die
  Pflichtprüfung „Commit hygiene“ (Teil von „Collect Results“) lässt einen PR mit unverifiziertem
  Commit, mit `Co-authored-by`-Trailer oder mit Agent-Signatur nicht durch.
- Conventional Commits: `fix:` → Patch, `feat:` → Minor, `feat!:`/`BREAKING CHANGE:` → Major.
  Scope optional (`fix(scope): ...`).
- Kein `Co-authored-by`-Trailer und keine Agent-Signatur (kein „Ona“, „Copilot“ o. ä.).

> **Im Codespace (Cloud):** GitHub konfiguriert Git-Identität und `gh`-Auth automatisch aus
> **deinem eigenen** Account — du committest ohnehin als du selbst. Beim lokal gestarteten
> Devcontainer (Reopen in Container) richtest du deine Identität selbst ein (wie oben). Der
> Container setzt in keinem Fall eine feste Identität oder ein Signing-Skript — das frühere
> `setup-git-signing.sh`, das eine feste Commit-Identität im Container erzwang, ist entfernt.

## Lizenz
- Alle Extensions stehen unter **GPL-3.0-or-later**; jede Extension liefert den unveränderten GPL-3.0-Text als `LICENSE.txt` mit.
- Jedes Manifest deklariert `LICENSE.txt` in der `<files>`-Liste, die es installiert (bei Komponenten in `<administration><files folder="…">`, bei mitgelieferten Unter-Plugins in deren eigenem Manifest). Joomla kopiert nur die dort aufgeführten Einträge, eine Datei allein im ZIP erreicht die installierte Extension nicht. `php shared/tests/requirements-check.php <Extension>` prüft das.
- Neue Dateien, die im Installationspaket ausgeliefert werden, tragen den Lizenzkopf mit `@copyright`, `@license` und `SPDX-License-Identifier: GPL-3.0-or-later` (Vorlage: `.claude/skills/joomla-extensions/references/conventions.md`). Testskripte, Docker- und CI-Hilfsdateien sind nicht Teil des Pakets und brauchen keinen Kopf.
- Fremdcode nur mit GPL-3.0-kompatibler Lizenz übernehmen (nie GPL-2.0-only); fremde Copyright-Hinweise nie entfernen, Quelle in `THIRD-PARTY-NOTICES.txt` der Extension festhalten.

## Label swiss made software
- Die Joomla- und J2Commerce-Extensions dieses Repos tragen das Label swiss made software (Logo und Satz im `README.md`). Das Label betrifft die Herstellung der Software, nicht den Ort, an dem Updates liegen.
- **Logo:** nur die unveränderte offizielle Vorlage, farbig oder schwarzweiss. Auf GitHub zusätzlich die Fassung mit weissem Rand für das dunkle Theme (Logopixel 1:1, nicht skaliert), weil der Verein keine Negativfassung anbietet. Das Logo verlinkt auf die Landingpage von swiss made software. Auf GitHub öffnet der Link im selben Fenster, weil GitHub `target` entfernt.
- **Herkunftsangaben** («Swiss Made», Labelname) nur, wie das Label es erlaubt, also für die Extensions dieses Repos.
- **Regel des Hauses, getrennt von den Label-Kriterien:** Kein ausländischer Dienst fest im Laufzeitcode und keiner als Vorgabewert. Alles Externe ist konfigurierbar und hat keine ausländische Vorgabe.
- **Bekannter Punkt:** Die Manifeste nennen GitHub (`raw.githubusercontent.com`) als Update-Server, die `script.php` mehrerer Extensions tragen dieselbe Adresse fest ein und registrieren sie bei Installation und Update neu, wenn sie fehlt (z.B. `j2commerce/com_j2commerce_importexport/script.php`). Die `updates/update.xml` verweisen auf Pakete in GitHub Releases, und Release-Workflows erzeugen diese Download-Adressen. Inhaltlich laufen darüber nur Versionsdaten und Pakete, keine Kunden- oder Rechnungsdaten. GitHub sieht dabei wie bei jedem Abruf die öffentliche IP-Adresse und die HTTP-Metadaten des abrufenden Joomla-Servers.
- **Ausnahme (Entscheid des Maintainers, 03.12.2026):** `plg_system_indexnow` gibt als Endpunkt den offiziellen, protokollneutralen Sammelendpunkt `https://api.indexnow.org/indexnow` vor (nur im Manifest, nicht im Laufzeitcode). Begründung: Plugin standardmässig deaktiviert, gemeldet werden nur eigene URLs, keine Personendaten. Einzelheiten im README des Plugins.
- **Prüfpunkte bei jeder Änderung:** keine neue externe Adresse im Laufzeitcode und kein neuer externer Vorgabewert ohne Entscheid des Maintainers. Logo und Link wie oben.
- Massgeblich ist die intern gepflegte SSOT (Handbuch, Abschnitt «Swiss Label Conformity»). Kurzfassung für die Skills: `.claude/skills/joomla-extensions/SKILL.md`, Abschnitt «swiss made software label».

## Pakete

Mehrteilige Erweiterungen (mehr als eine installierbare Erweiterung) werden immer als echtes
Joomla-Paket `pkg_*` ausgeliefert, einteilige als eigenes ZIP. Das Paket ist das Release-Asset, die
ZIPs der Teile liegen nur darin. `shared/tests/package-structure-check.php` (Job «Infrastructure
Tests») erzwingt das; Einzelheiten: Skill `joomla-extensions`, `references/conventions.md`, «Packaging».
Pakete: `pkg_dmarcreports`, `pkg_appointments`, `pkg_privacy_j2commerce`. Wird eine eigenständige Erweiterung
zum Paket, behält das Paket ihren Tag-Präfix, übernimmt bestehende Installationen selbst (gleiche
Zeilen in `#__extensions`, kein manueller Schritt) und ihr bisheriger Update-Kanal kündigt das Paket an.

## Skills
Detailwissen liegt in `.claude/skills/`. Vor repo-spezifischen Aufgaben den passenden Skill lesen.

## Repo-spezifisch (Joomla)
Auf `main` verlangen das Organization-Ruleset und der Branch-Schutz dieses Repos verifizierte
Signaturen auf jedem Commit eines PR; der signierte Squash-Merge ersetzt diese Prüfung nicht.
Unsignierte Commits im Feature-Branch sind nicht erlaubt (siehe „Commit-Konventionen“).

Die vollständigen Identitäts- und Signing-Konventionen in diesem Abschnitt und unter
„Commit-Konventionen“ sind eigenständig und für externe Contributor ausreichend.

Organization members: the authoritative conventions are maintained internally (single source of truth); consult your internal onboarding.

Generische Extensions in diesem Repository:
- `plg_ajax_joomlaajaxforms`
- `plg_osmap_j2commerce`
- `com_dmarcreports`
- `mod_dmarcreports`
- `plg_task_dmarcreports`
- `plg_system_dmarcmtasts`
- `plg_system_privacyrequests`
- `plg_system_indexnow`
- `plg_system_acymarchive`
- `pkg_dmarcreports`
- `com_appointments` (ausgeliefert als `pkg_appointments`)
- `pkg_appointments`
- J2Commerce-Extensions (`plg_privacy_j2commerce` ausgeliefert als `pkg_privacy_j2commerce`)

Release-CI leitet die Version aus Conventional Commits ab (`fix(...)` = Patch, `feat(...)` = Minor, `feat!`/`BREAKING CHANGE` = Major).
Nicht erkannte Präfixe (z. B. `docs:` oder `chore:`) lösen keinen Release aus. Nur wenn ein Versionssprung gewollt ist, wird die Änderung als `fix(...)` oder `feat(...)` mit passendem Scope formuliert.

Festgehaltene Entscheidungen (Details im Skill `joomla-extensions`):
- Alle Extensions verlangen Joomla 5.4 oder neuer; die Anhebung der Mindestversion wird als Patch-Release ausgeliefert.
- Die CI testet immer die neuesten Joomla-5.4.x- und 6.x-Releases und die neuesten Shop-Stände, nie einen Pin: J2Commerce 6 als neuester abgeglichener Commit von `main`, J2Store 4 als neuestes Release mit geprüfter sha256-Prüfsumme (`.github/actions/resolve-shops`, einmal je Lauf).
- Deprecation-Gate in den produktionsnahen Lanes und statischer Scan nach veralteten Joomla-APIs in jeder Workflow-Datei; beide müssen grün sein.
- Plugin-Service-Provider übergeben den Dispatcher weder im Konstruktor noch per `setDispatcher()`.
- Pro Extension existiert nur das neueste GitHub-Release; ältere Releases und Tags löscht der Publish-Workflow bewusst.
- OSMap: Sind J2Store und J2Commerce gleichzeitig aktiv, hat `com_j2store` Vorrang — dessen Menüeinträge werden weiter ausgeliefert, nur `com_j2commerce`-Menüeinträge werden übersprungen (Issue #182). Zeigen die Live-Shop-Menüeinträge bereits auf `com_j2commerce`, fehlen deren URLs, bis J2Store deaktiviert ist; die Migrationsreihenfolge im OSMap-README vermeidet das.
- Lizenz: Umstellung auf GPL-3.0-or-later mit Regeln für fremden Code in einem eigenen PR (#189).

Skills liegen in:
- `.claude/skills/joomla-extensions`
- `.claude/skills/privacy-plugin`
- `.claude/skills/dmarc-reports`
- `.claude/skills/appointments`

Sprachen: Jede Erweiterung und jedes Unter-Plugin liefert genau `de-DE`, `en-GB` und `fr-FR`
mit vollständiger Schlüsselparität. `de-DE` enthält Schweizer Hochdeutsch; keine `de-CH`-Ordner
oder Build-Kopien. Details: Skill `joomla-extensions`, `references/conventions.md`, „Language Files“.
Auch alle E-Mail-Vorlagen in diesen drei Sprachen; Empfängerkonto, sonst Site-Standardsprache
(auch bei Gästen). Details und Sender-Inventar: `README.md`, „E-mail templates“.

**Jede Extension hat eine Hilfeseite.** Sie ist dort erreichbar, wo der Administrator mit der Extension arbeitet, und erklärt in den drei Sprachen, was die Extension tut, wie sie funktioniert und was zu tun ist. Komponenten haben eine Hilfeansicht (`tmpl/help`), die jede Backend-Ansicht über die Schaltfläche «Hilfe» der Werkzeugleiste öffnet. Plugins und Module haben entweder einen eigenen Tab «Hilfe» (erster eigener Tab, Feld `helppage`) oder verweisen über `<help url>` im Manifest und einen Hinweis oben in den Optionen auf die Hilfeansicht ihrer Komponente. Ein Hinweis allein in einem Optionen-Tab genügt nicht. `shared/tests/help-lint.php` prüft das in jedem Extension-Workflow. Details: `README.md`, «Help pages», und Skill `joomla-extensions`.

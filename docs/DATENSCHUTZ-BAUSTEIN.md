# Textbaustein für die Datenschutzerklärung

Vorschlag für einen Abschnitt in der Datenschutzerklärung der Schule. Bitte an die eigene Situation anpassen
(Name der Plattform, Verantwortliche, Speicherdauer, Hoster) und mit der oder dem Datenschutzbeauftragten abstimmen –
das ist keine Rechtsberatung.

---

### Digitale Pinnwände („Kartenwand“)

Wir betreiben unter *[Adresse]* digitale Pinnwände für den Unterricht. Die Plattform läuft auf unserem eigenen
Webspace bei *[Hoster]*; es werden keine Dienste Dritter eingebunden (keine externen Schriften, kein Tracking).

**Verarbeitete Daten bei angemeldeten Nutzerinnen und Nutzern:** Vor- und Nachname, Benutzername, ggf. E-Mail-Adresse,
Rolle und Klassenzugehörigkeit (aus der Schulverwaltung), Zeitpunkt der letzten Anmeldung sowie die selbst erstellten
Pinnwände, Karten und Anhänge. Zweck: Bereitstellung der Pinnwände im Unterricht. Rechtsgrundlage: *[z. B. Art. 6 Abs. 1
lit. e DSGVO i. V. m. dem Schulgesetz des Landes]*.

**Gäste ohne Konto (öffentlicher Schreib-Link):** Gespeichert werden die Karteninhalte, ein freiwillig angegebener
Name und ein Prüfwert der Gast-Kennung (siehe Cookies). Es werden keine IP-Adressen in der Datenbank gespeichert.

**Cookies und lokaler Speicher.** Wir verwenden ausschließlich technisch notwendige Speicher (§ 25 Abs. 2 Nr. 2 TDDDG):

| Name | Art | Zweck | Dauer |
|---|---|---|---|
| `KWSESS` | Cookie | Anmeldung bzw. Zugang zu einer Pinnwand, Schutz vor Formular-Missbrauch (CSRF) | bis zum Schließen des Browsers, max. *[10]* Stunden ohne Aktivität |
| `kw_guest` | Cookie | nur bei Gästen über einen Schreib-Link: Zufallskennung, damit eigene Karten im selben Browser bearbeitet und gelöscht werden können; serverseitig wird nur ein Hashwert gespeichert | 180 Tage |
| `kw_guest_name` | sessionStorage | freiwillig angegebener Name eines Gastes | bis zum Schließen des Tabs |
| `kw_print` | localStorage | zuletzt gewählte Druckeinstellungen (nur im Browser, wird nicht übertragen) | bis zum Löschen der Website-Daten |

Der Bot-Schutz bei der Anmeldung (ALTCHA) arbeitet ohne Cookies und ohne externe Dienste.

**Auskunft.** Auf Anfrage stellt die Schule alle zu einer Person gespeicherten Daten (Konto, Klassen, Freigaben, Karten
und Anhänge) als Datei zusammen (Art. 15 DSGVO). Karten, die Gäste ohne Konto geschrieben haben, sind keiner Person
zugeordnet und können deshalb nicht beauskunftet werden.

**Löschung.** Konten, die nicht mehr in der Schulverwaltung geführt werden, werden deaktiviert und *[nach … / zum
Schuljahresende]* gelöscht. Beiträge auf Pinnwänden anderer bleiben dabei ohne Namen („ehemaliger Nutzer“) erhalten.

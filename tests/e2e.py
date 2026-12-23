#!/usr/bin/env python3
"""Installs a real Matomo in Docker and gives it websites whose domains and certificates end soon.

    python3 tests/e2e.py 6.0

The registry, the websites and the mail server are stand-ins on this machine.
"""
import email
import email.policy
import http.server
import json
import pathlib
import re
import socketserver
import ssl
import subprocess
import sys
import tempfile
import threading
import time

import matomo
from matomo import check, console

NAMES = ["shop.example.co.uk", "www.example.org", "blog.example.org", "fine.example.net"]
DAY = 86400
now = int(time.time())
ends = {"example.co.uk": now + 9 * DAY + 600, "example.org": now + 200 * DAY, "example.net": now + 100 * DAY}
down = set()
asked, mails, full = [], [], []


class Registry(http.server.BaseHTTPRequestHandler):
    """IANA's list and the registries behind it."""
    def do_GET(self):
        asked.append(self.path)
        here = f"http://host.docker.internal:{self.server.server_port}"
        if self.path == "/dns.json":
            return self.answer(200, {"services": [[["uk"], [f"{here}/uk/"]], [["org", "net"], [f"{here}/gtld"]]]})
        name = self.path.rsplit("/domain/", 1)[-1]
        if name in down:
            return self.answer(503, {})
        if name == "co.uk":  # as Nominet does: an answer, but no date
            return self.answer(200, {"objectClassName": "domain", "ldhName": name, "events": [
                {"eventAction": "last update of RDAP database", "eventDate": "2026-01-01T00:00:00Z"}]})
        if name in ends:
            return self.answer(200, {"objectClassName": "domain", "ldhName": name, "events": [
                {"eventAction": "registration", "eventDate": "2001-01-01T00:00:00Z"},
                {"eventAction": "expiration", "eventDate": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(ends[name]))}]})
        self.answer(404, {"errorCode": 404})

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/rdap+json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def log_message(self, *_):
        pass


class Mail(socketserver.StreamRequestHandler):
    """Takes every email it is given."""
    def handle(self):
        say = lambda line: self.wfile.write(line.encode() + b"\r\n")
        say("220 test")
        while line := self.rfile.readline().decode().strip():
            if line.upper() == "DATA":
                say("354 go on")
                text = b""
                while (part := self.rfile.readline()) not in (b".\r\n", b""):
                    text += part
                mails.append(email.message_from_bytes(text, policy=email.policy.default))
            say("221 bye" if line.upper() == "QUIT" else "550 no" if full and line.upper().startswith("RCPT") else "250 ok")
            if line.upper() == "QUIT":
                break


def serve(server):
    threading.Thread(target=server.serve_forever, daemon=True).start()
    return server


def website(name, days):
    """A website with a certificate that ends in so many days."""
    key, certificate = work / f"{name}.key", work / f"{name}.pem"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", key, "-out", certificate, "-days", str(days),
                    "-subj", f"/CN={name}"], check=True, capture_output=True)
    server = http.server.ThreadingHTTPServer(("0.0.0.0", 0), http.server.SimpleHTTPRequestHandler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(certificate, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.handle_error = lambda *_: None
    return serve(server).server_port


def night():
    """What Matomo does every night."""
    mails.clear()
    asked.clear()
    print("  ", console("scheduled-tasks:run", "Piwik\\Plugins\\DomainExpiry\\Tasks.check", "--force")[-600:])
    return mails[:]


def later(days):
    """Moves what Matomo has read this many days into the past."""
    matomo.docker("exec", "matomo-db", "mariadb", "-uroot", "-proot", "matomo", "-e",
                  "UPDATE matomo_option SET option_value = REGEXP_REPLACE(option_value, '\"checked\":[0-9]+', '\"checked\":1') WHERE option_name = 'DomainExpiry.dates'", check=True)
    for name in ends:
        ends[name] -= days * DAY


work = pathlib.Path(tempfile.mkdtemp())
registry = serve(http.server.ThreadingHTTPServer(("0.0.0.0", 0), Registry)).server_port
post = serve(socketserver.ThreadingTCPServer(("0.0.0.0", 0), Mail)).server_address[1]
shop, www, blog = website("shop.example.co.uk", 80), website("www.example.org", 2), website("blog.example.org", 60)

sara = matomo.start(sys.argv[1] if len(sys.argv) > 1 else "latest", "DomainExpiry", NAMES)
matomo.config("DomainExpiry", registries=f"http://host.docker.internal:{registry}/dns.json")
matomo.config("General", noreply_email_address="matomo@example.org")
matomo.config("mail", transport="smtp", host="host.docker.internal", port=post)
sara.api("SitesManager.updateSite", idSite=1, **{"urls[0]": f"https://shop.example.co.uk:{shop}", "urls[1]": f"https://www.example.org:{www}",
                                                 "urls[2]": f"https://blog.example.org:{blog}/de/"})
second = sara.api("SitesManager.addSite", siteName="Second", **{"urls[0]": "https://fine.example.net", "urls[1]": "http://192.0.2.1", "urls[2]": "http://intranet.local"})["value"]


def dates(site=1):
    return {row["host"].split(":")[0]: row for row in sara.api("DomainExpiry.getExpiry", idSite=site)}


# Before the first night
rows = dates()
check("a new website waits for its first night", set(rows) == set(NAMES[:3]) and all(r["domain_note"] == "waiting" for r in rows.values()), rows)

# The first night
full.append("the mail server takes nothing")
check("an email that is refused", night() == [])
full.clear()
first = asked[:]
got = night()
rows = dates()
print("  ", rows)
day = lambda text: time.strftime("%Y-%m-%d", time.gmtime(text))
check("the domain under co.uk is found", rows["shop.example.co.uk"]["domain"] == "example.co.uk" and rows["shop.example.co.uk"]["domain_expires"][:10] == day(ends["example.co.uk"]), rows)
check("two names of one domain are asked for once", sum(a.endswith("/example.org") for a in first) == 1 and rows["blog.example.org"]["domain"] == rows["www.example.org"]["domain"] == "example.org", first)
check("each address has the date of its own certificate", rows["www.example.org"]["certificate_expires"][:10] == day(now + 2 * DAY)
      and rows["blog.example.org"]["certificate_expires"][:10] == day(now + 60 * DAY), rows)
other = dates(second)
check("an IP address and a name inside a network are left out", set(other) == {"fine.example.net"}, other)
check("a website that does not answer says so", other["fine.example.net"]["certificate_note"] == "none" and other["fine.example.net"]["domain_expires"], other)
check("goes out the next night", len(got) == 1 and got[0]["To"] == "sara@example.org", [str(m)[:600] for m in got])
text = got[0].get_body(("html", "plain")).get_content()
print("  ", got[0]["Subject"], "|", matomo.words(text))
check("about the two that end soon, and no other", "2 domains or SSL certificates" in got[0]["Subject"] and "example.co.uk" in text and "www.example.org" in text
      and "blog.example.org" not in text and "fine.example.net" not in text, text)

# The next nights
check("the same step is not told twice", night() == [], [str(m)[:600] for m in mails])
check("and what is not due is not asked for", asked == [], asked)
later(3)
got = night()
check("the next step is told", len(got) == 1 and "The domain example.co.uk expires on" in got[0]["Subject"], [m["Subject"] for m in got])
later(10)
down.add("example.co.uk")
night()
check("a registry that is down does not erase the date", dates()["shop.example.co.uk"]["domain_expires"], dates())
down.clear()
later(0)
got = night()
check("an expired domain is told", len(got) == 1 and "The domain example.co.uk expired on" in got[0]["Subject"], [m["Subject"] for m in got])
ends["example.co.uk"] = now + 365 * DAY
later(0)
check("a renewed domain is quiet again", night() == [] and dates()["shop.example.co.uk"]["domain_expires"][:4] == time.strftime("%Y", time.gmtime(now + 365 * DAY)), dates())

# The pages
token, sara.token = sara.token, None
answer = matomo.Browser().api("DomainExpiry.getExpiry", idSite=1)
check("someone who may not see the website gets nothing", "error" == (answer.get("result") if isinstance(answer, dict) else ""), answer)
sara.token = token
sara.open("/index.php?module=Login")
fields = {name: value for name, value in re.findall(r'name="(form_nonce|form_redirect)"[^>]*value="([^"]*)"', sara.page)}
sara.open("/index.php?module=Login", {**fields, "form_login": matomo.LOGIN, "form_password": matomo.PASSWORD})
page = sara.open("/index.php?module=DomainExpiry&action=index&idSite=1&period=day&date=today")
seen = matomo.words(page)
check("the list opens in the administration", all(name in seen for name in NAMES) and "days left" in seen and "No certificate could be read" in seen, seen[-2500:])
form = re.search(r'<form method="post" action="([^"]*action=check[^"]*)">\s*<input type="hidden" name="nonce" value="([^"]+)"', page)
check("it has a button", form, page[-3000:])
asked.clear()
page = sara.open(matomo.html.unescape(form[1]), {"nonce": form[2]})
check("the button reads the dates now", "days left" in matomo.words(page) and any("/domain/" in a for a in asked), (asked, matomo.words(page)[-800:]))
asked.clear()
page = sara.open(matomo.html.unescape(form[1]), {"nonce": "wrong"}, refused=True)
check("but not for another website's form", not asked and "days left" not in matomo.words(page), (asked, matomo.words(page)[-800:]))
page = sara.open(f"/index.php?module=Widgetize&action=iframe&disableLink=1&widget=1&moduleToWidgetize=DomainExpiry&actionToWidgetize=getExpiry&idSite=1&period=day&date=today")
seen = matomo.words(page)
check("the widget shows this website only", "shop.example.co.uk" in seen and "fine.example.net" not in seen, seen[-1500:])

# Settings
matomo.config("General", enable_internet_features=0)
later(0)
night()
check("nothing is asked when Matomo may not use the internet", asked == [], asked)
console("plugin:deactivate", "DomainExpiry")
check("Matomo works after the plugin is turned off", "value" in sara.api("API.getMatomoVersion"))
print("all good on Matomo", sara.api("API.getMatomoVersion")["value"])

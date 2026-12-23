"""A real Matomo in Docker, installed through its own web installer."""
import html
import http.cookiejar
import json
import pathlib
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

SITE = "http://127.0.0.1:8086"
LOGIN, PASSWORD = "sara", "a-long-Password-1"


def docker(*arguments, check=False):
    done = subprocess.run(["docker", *arguments], capture_output=True, text=True)
    if check and done.returncode:
        sys.exit(f"docker {' '.join(arguments)}\n{done.stdout}{done.stderr}")
    return (done.stdout + done.stderr).strip()


def check(what, good, seen=None):
    print(("ok   " if good else "FAIL ") + what, "" if good else repr(seen)[:3000], flush=True)
    if not good:
        print(docker("logs", "--tail", "30", "matomo"))
        print(docker("exec", "matomo", "sh", "-c", "tail -n 40 tmp/logs/*.log"))
        sys.exit(1)


def words(page):
    """What a person reads on the page."""
    page = re.sub(r"<(script|style)\b.*?</\1>", " ", page, flags=re.S)
    return re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", page))).strip()


class Browser:
    def __init__(self):
        self.web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.page = self.address = ""

    def open(self, address, data=None, refused=False):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            with self.web.open(urllib.parse.urljoin(self.address or SITE + "/", address), body, timeout=120) as answer:
                self.address, self.page = answer.geturl(), answer.read().decode()
        except urllib.error.HTTPError as e:
            self.page = e.read().decode()
            check(f"{address} opens", refused, (e.code, words(self.page)[:1500]))
        return self.page

    def submit(self, **fields):
        """Sends the page's form, with its own values where none is given."""
        form = re.search(r"<form[^>]*>(.*?)</form>", self.page, re.S)
        check("the installer shows a form", form, words(self.page)[-1500:])
        values = {}
        for tag in re.findall(r"<input[^>]*>", form[1]):
            found = dict(re.findall(r'([\w-]+)="([^"]*)"', tag))
            if "name" in found and found.get("type") != "checkbox":
                values[found["name"]] = html.unescape(found.get("value", ""))
        for name, options in re.findall(r'<select[^>]*name="([^"]+)"[^>]*>(.*?)</select>', form[1], re.S):
            chosen = re.search(r'<option[^>]*selected[^>]*>', options) or re.search(r"<option[^>]*>", options)
            value = re.search(r'value="([^"]*)"', chosen[0])
            values[name] = html.unescape(value[1]) if value else ""
        return self.open(self.address, {**values, **fields})

    def next(self, step):
        """Follows the installer's link to a step."""
        links = [html.unescape(a) for a in re.findall(r'href="([^"]+)"', self.page)]
        link = next((a for a in links if f"action={step}" in a), None)
        check(f"the installer goes on to {step}", link, (self.address, words(self.page)[-2000:]))
        return self.open(link)


def start(version, plugin, names=(), exclude=(".git", ".github", "tests")):
    """Installs Matomo and the plugin, with names that lead to this machine, and returns the person who installed it, signed in to the API."""
    folder = pathlib.Path(__file__).resolve().parent.parent
    docker("rm", "-f", "matomo", "matomo-db")
    docker("network", "create", "matomo")
    docker("run", "-d", "--name", "matomo-db", "--network", "matomo", "-e", "MARIADB_ROOT_PASSWORD=root", "-e", "MARIADB_DATABASE=matomo",
           "mariadb:11", "--max-allowed-packet=64M", check=True)
    docker("run", "-d", "--name", "matomo", "--network", "matomo", "-p", "8086:80", "--add-host", "host.docker.internal:host-gateway",
           *(part for name in names for part in ("--add-host", f"{name}:host-gateway")), f"matomo:{version}", check=True)
    for _ in range(90):
        ready = "ready for connections" in docker("exec", "matomo-db", "sh", "-c", "mariadb -uroot -proot -e 'select \"ready for connections\"' matomo")
        if ready and docker("exec", "matomo", "sh", "-c", "test -f console && test -f core/Version.php && echo yes") == "yes":
            try:
                urllib.request.urlopen(SITE, timeout=60).read()
                break
            except OSError:
                pass
        time.sleep(1)

    me = Browser()
    me.open("/")
    me.next("systemCheck")
    me.next("databaseSetup")
    me.submit(host="matomo-db", username="root", password="root", dbname="matomo", tables_prefix="matomo_")
    if "action=setupSuperUser" not in me.page:
        me.next("tablesCreation")
    me.next("setupSuperUser")
    me.submit(login=LOGIN, password=PASSWORD, password_bis=PASSWORD, email="sara@example.org")
    me.submit(siteName="Shop", url="https://shop.example.org", timezone="UTC", ecommerce="0")
    me.next("finished")
    me.submit()

    docker("exec", "matomo", "mkdir", "-p", f"plugins/{plugin}", check=True)
    for part in folder.iterdir():
        if part.name not in exclude:
            docker("cp", str(part), f"matomo:/var/www/html/plugins/{plugin}/", check=True)
    docker("exec", "matomo", "chown", "-R", "www-data:www-data", f"plugins/{plugin}", check=True)
    print(console("core:version"), console("plugin:activate", plugin), sep="\n")
    me.token = me.api("UsersManager.createAppSpecificTokenAuth", userLogin=LOGIN, passwordConfirmation=PASSWORD, description="test")["value"]
    return me


def console(*arguments):
    return docker("exec", "-u", "www-data", "matomo", "./console", *arguments, "--no-ansi")


def config(section, **values):
    for name, value in values.items():
        print(console("config:set", f"--section={section}", f"--key={name}", f"--value={value}"))


def api(self, method, **parameters):
    data = {"module": "API", "format": "json", "method": method, **parameters}
    if getattr(self, "token", None):
        data["token_auth"] = self.token
    request = urllib.request.Request(f"{SITE}/index.php", urllib.parse.urlencode(data).encode())
    try:
        with urllib.request.urlopen(request, timeout=120) as answer:
            text = answer.read().decode()
    except urllib.error.HTTPError as e:
        text = e.read().decode()
    try:
        return json.loads(text)
    except ValueError:
        check(f"{method} answers in JSON", False, text)


Browser.api = api

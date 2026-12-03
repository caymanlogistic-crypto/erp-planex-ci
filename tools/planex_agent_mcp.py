#!/usr/bin/env python3
"""Small stdio MCP bridge to the session-protected ERP agent API.

No database access, arbitrary URLs or credential persistence.
"""
from __future__ import annotations

import html.parser
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get("PLANEX_AGENT_BASE_URL", "https://plan-ex.ru/erpv2").rstrip("/")
DEFAULT_DOWNLOAD_DIR = (r"C:\plan-ex\ERP-PLANEX\local\agent-downloads" if os.name == "nt"
                        else str(pathlib.Path.home() / ".local" / "share" / "erp-planex" / "agent-downloads"))
DOWNLOAD_DIR = pathlib.Path(os.environ.get("PLANEX_AGENT_DOWNLOAD_DIR", DEFAULT_DOWNLOAD_DIR))
COOKIES = http.cookiejar.CookieJar()
OPENER = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(COOKIES))
MAX_BYTES = 2_000_000
PREVIEW_CSRF = {}


class CsrfParser(html.parser.HTMLParser):
    def __init__(self):
        super().__init__()
        self.token = ""

    def handle_starttag(self, tag, attrs):
        if tag != "input":
            return
        data = dict(attrs)
        if data.get("name") == "_csrf_token":
            self.token = data.get("value", "")


def request(path: str, data: bytes | None = None, limit: int = MAX_BYTES):
    if not path.startswith("/") or path.startswith("//") or ".." in path.split("/"):
        raise ValueError("Invalid ERP path")
    url = BASE + path
    result = OPENER.open(urllib.request.Request(url, data=data, headers={"Accept": "application/json"}), timeout=20)
    if urllib.parse.urlsplit(result.url).netloc != urllib.parse.urlsplit(BASE).netloc:
        raise RuntimeError("ERP redirected to another host")
    body = result.read(limit + 1)
    if len(body) > limit:
        raise RuntimeError("ERP response exceeded size limit")
    return result, body


def authenticate():
    login, password = credentials()
    result, body = request("/login")
    parser = CsrfParser()
    parser.feed(body.decode("utf-8", "replace"))
    if not parser.token:
        raise RuntimeError("ERP login form has no CSRF token")
    form = urllib.parse.urlencode({"login": login, "password": password, "_csrf_token": parser.token}).encode()
    result, _ = request("/login", form)
    if urllib.parse.urlsplit(result.url).path.endswith("/login"):
        raise RuntimeError("ERP login failed")


def credentials():
    login = os.environ.get("PLANEX_AGENT_LOGIN", "")
    password = os.environ.get("PLANEX_AGENT_PASSWORD", "")
    if login and password:
        return login, password
    if os.name != "nt":
        raise RuntimeError("ERP credentials are unavailable")
    path = os.environ.get("PLANEX_AGENT_CREDENTIAL_FILE",
                          r"C:\plan-ex\ERP-PLANEX\local\secrets\erp-visual-review.credential.xml")
    if not pathlib.Path(path).is_file():
        raise RuntimeError("Protected gpt credential is unavailable")
    command = ("$c=Import-Clixml -LiteralPath $env:PLANEX_AGENT_CREDENTIAL_FILE; "
               "if($c -isnot [pscredential]){exit 2}; "
               "[pscustomobject]@{login=$c.UserName;password=$c.GetNetworkCredential().Password} | ConvertTo-Json -Compress")
    env = dict(os.environ, PLANEX_AGENT_CREDENTIAL_FILE=path)
    try:
        result = subprocess.run(["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", command],
                                env=env, text=True, capture_output=True, timeout=15, check=True)
        payload = json.loads(result.stdout)
        if not payload.get("login") or not payload.get("password"):
            raise ValueError("empty credential")
        return payload["login"], payload["password"]
    except (OSError, subprocess.SubprocessError, ValueError, KeyError) as exc:
        raise RuntimeError("Protected gpt credential could not be read") from exc


def get_json(path: str, params: dict):
    query = urllib.parse.urlencode({key: value for key, value in params.items() if value is not None})
    target = path + ("?" + query if query else "")
    result, body = request(target)
    if result.headers.get_content_type() != "application/json":
        authenticate()
        result, body = request(target)
    if result.headers.get_content_type() != "application/json":
        raise RuntimeError("ERP did not return JSON; check account access")
    return json.loads(body)


def post_json(path: str, params: dict):
    form = urllib.parse.urlencode(params).encode()
    result, body = request(path, form)
    if result.headers.get_content_type() != "application/json":
        raise RuntimeError("ERP did not return JSON; check session and permissions")
    return json.loads(body)


def save_document(path: str):
    parsed = urllib.parse.urlsplit(path)
    if parsed.scheme or parsed.netloc or parsed.query or parsed.fragment:
        raise ValueError("Only ERP document paths are accepted")
    patterns = [
        r"/company/agent-read/closing-documents/[1-9]\d*/documents/[1-9]\d*",
        r"/company/agent-read/contracts/[1-9]\d*/download",
        r"/company/logistics-assistant/[1-9]\d*/documents/[1-9]\d*",
        r"/company/document-generator/generated/[1-9]\d*/download",
    ]
    base_path = urllib.parse.urlsplit(BASE).path.rstrip("/")
    internal = parsed.path.removeprefix(base_path)
    if not any(re.fullmatch(pattern, internal) for pattern in patterns):
        raise ValueError("Document path is outside the agent connector")
    if not list(COOKIES):
        authenticate()
    result, body = request(internal, limit=100_000_000)
    mime = result.headers.get_content_type()
    if mime in ("text/html", "application/json"):
        raise RuntimeError("ERP did not return a document; check account access")
    suffix = {"application/pdf": ".pdf", "application/vnd.openxmlformats-officedocument.wordprocessingml.document": ".docx",
              "image/jpeg": ".jpg", "image/png": ".png",
              "image/webp": ".webp", "image/tiff": ".tiff"}.get(mime, ".bin")
    DOWNLOAD_DIR.mkdir(mode=0o700, parents=True, exist_ok=True)
    name = "planex-" + "-".join(re.findall(r"\d+", internal)) + "-" + hashlib.sha256(internal.encode()).hexdigest()[:10] + suffix
    target = DOWNLOAD_DIR / name
    target.write_bytes(body)
    return {"path": str(target.resolve()), "bytes": len(body), "mime_type": mime}


TOOLS = [
    ("list_trips", "Список доступных рейсов и, при наличии прав руководителя, плановые суммы.",
     {"status": "string", "company": "string", "q": "string", "manager": "integer", "limit": "integer"}),
    ("get_trip", "Карточка рейса по внутреннему id.", {"id": "integer"}),
    ("list_closing_documents", "Закрывающие документы и адреса скачивания доступных рейсов.",
     {"trip_id": "integer", "limit": "integer"}),
    ("list_contracts", "Существующие договоры логистов и адреса PDF.", {"limit": "integer"}),
    ("list_carrier_documents", "Все активные сканы ТН по заявкам рейса, переданные в модуль сбора документов.", {"trip_id": "integer"}),
    ("list_client_documents", "Созданные договор, счёт и акт/УПД клиента по рейсу с фактическими номерами.", {"trip_id": "integer"}),
    ("prepare_client_package", "Проверить создание клиентского договора со счётом и актом/УПД. Ничего не создаёт; возвращает номер и токен подтверждения.",
     {"trip_id": "integer", "client_id": "integer", "variant": "string", "contract_date": "string",
      "invoice_date": "string", "act_date": "string", "contract_number": "string"}),
    ("create_client_package", "Создать проверенный комплект клиенту по preview_token. Меняет данные ERP; нужен конкретный запрос владельца. Перезапись запрещена.",
     {"preview_token": "string"}),
    ("download_document", "Скачать разрешённый документ ERP в локальный каталог.", {"path": "string"}),
]


def tool_definition(item):
    name, description, fields = item
    required = (["id"] if name == "get_trip" else ["path"] if name == "download_document" else
                ["trip_id", "client_id", "variant", "contract_date", "invoice_date", "act_date"] if name == "prepare_client_package" else
                ["preview_token"] if name == "create_client_package" else
                ["trip_id"] if name in ("list_carrier_documents", "list_client_documents") else [])
    return {"name": name, "description": description,
            "inputSchema": {"type": "object", "properties": {key: {"type": kind} for key, kind in fields.items()},
                            "required": required, "additionalProperties": False}}


def invoke(name, args):
    if name == "list_trips":
        return get_json("/company/agent-read/trips", args)
    if name == "get_trip":
        return get_json("/company/agent-read/trips/" + str(int(args["id"])), {})
    if name == "list_closing_documents":
        return get_json("/company/agent-read/closing-documents", args)
    if name == "list_contracts":
        return get_json("/company/agent-read/contracts", args)
    if name == "list_carrier_documents":
        return get_json("/company/agent-read/carrier-documents/" + str(int(args["trip_id"])), {})
    if name == "list_client_documents":
        return get_json("/company/agent-read/client-documents", args)
    if name == "prepare_client_package":
        payload = get_json("/company/agent-read/client-package/prepare", args)
        csrf = payload.pop("csrf_token", None)
        if csrf and payload.get("preview_token"):
            PREVIEW_CSRF[payload["preview_token"]] = csrf
        return payload
    if name == "create_client_package":
        token = args["preview_token"]
        csrf = PREVIEW_CSRF.pop(token, None)
        if not csrf:
            raise ValueError("Run prepare_client_package in this MCP session first")
        return post_json("/company/agent-read/client-package/create",
                         {"preview_token": token, "_csrf_token": csrf})
    if name == "download_document":
        return save_document(args["path"])
    raise ValueError("Unknown tool")


def send(payload):
    sys.stdout.write(json.dumps(payload, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def main():
    for line in sys.stdin:
        try:
            msg = json.loads(line)
            if "id" not in msg:
                continue
            method = msg.get("method")
            if method == "initialize":
                result = {"protocolVersion": "2025-03-26", "capabilities": {"tools": {}},
                          "serverInfo": {"name": "erp-planex-read", "version": "0.1.0"}}
            elif method == "tools/list":
                result = {"tools": [tool_definition(item) for item in TOOLS]}
            elif method == "tools/call":
                params = msg.get("params") or {}
                result = {"content": [{"type": "text", "text": json.dumps(invoke(params["name"], params.get("arguments") or {}), ensure_ascii=False)}]}
            elif method == "ping":
                result = {}
            else:
                send({"jsonrpc": "2.0", "id": msg["id"], "error": {"code": -32601, "message": "Method not found"}})
                continue
            send({"jsonrpc": "2.0", "id": msg["id"], "result": result})
        except Exception as exc:
            if "id" in locals().get("msg", {}):
                if msg.get("method") == "tools/call":
                    send({"jsonrpc": "2.0", "id": msg["id"], "result": {"content": [{"type": "text", "text": str(exc)}], "isError": True}})
                else:
                    send({"jsonrpc": "2.0", "id": msg["id"], "error": {"code": -32603, "message": str(exc)}})


if __name__ == "__main__":
    main()

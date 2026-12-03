"""Offline contract for the guarded ERP MCP bridge."""
import importlib.util
import pathlib
import sys

root = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("planex_agent_mcp", root / "tools" / "planex_agent_mcp.py")
module = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = module
spec.loader.exec_module(module)

names = {item["name"] for item in map(module.tool_definition, module.TOOLS)}
assert {"list_carrier_documents", "list_client_documents", "prepare_client_package", "create_client_package"} <= names

calls = []


def fake_get(path, args):
    calls.append(("GET", path, args))
    return {"ok": True, "preview_token": "nonce", "csrf_token": "csrf", "preview": {"contract_number": "26-144"}}


def fake_post(path, args):
    calls.append(("POST", path, args))
    return {"ok": True}


module.get_json = fake_get
module.post_json = fake_post
preview = module.invoke("prepare_client_package", {"trip_id": 7, "client_id": 3, "variant": "act",
                                                    "contract_date": "2026-12-03", "invoice_date": "2026-12-03",
                                                    "act_date": "2026-12-03"})
assert "csrf_token" not in preview and preview["preview"]["contract_number"] == "26-144"
assert module.invoke("create_client_package", {"preview_token": "nonce"}) == {"ok": True}
assert calls[-1] == ("POST", "/company/agent-read/client-package/create",
                     {"preview_token": "nonce", "_csrf_token": "csrf"})
try:
    module.invoke("create_client_package", {"preview_token": "nonce"})
except ValueError:
    pass
else:
    raise AssertionError("Preview token was replayed")

for path in ("https://evil.example/secret", "/company/document-generator/templates/1/download"):
    try:
        module.save_document(path)
    except ValueError:
        pass
    else:
        raise AssertionError("Arbitrary document path accepted")

print("AGENT_MCP_CONTRACT_PASS")

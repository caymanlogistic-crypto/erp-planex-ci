import importlib.util
import json
import pathlib
import subprocess
import sys
import unittest
from unittest import mock

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "tools" / "planex_agent_mcp.py"
spec = importlib.util.spec_from_file_location("planex_agent_mcp", SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class AgentMcpTest(unittest.TestCase):
    def test_stdio_protocol_and_tool_inventory(self):
        messages = [
            {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}},
            {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}},
        ]
        run = subprocess.run([sys.executable, str(SCRIPT)], input="\n".join(map(json.dumps, messages)) + "\n",
                             text=True, capture_output=True, check=True)
        replies = [json.loads(line) for line in run.stdout.splitlines()]
        self.assertEqual(replies[0]["result"]["serverInfo"]["name"], "erp-planex-read")
        self.assertEqual({tool["name"] for tool in replies[1]["result"]["tools"]},
                         {"list_trips", "get_trip", "list_closing_documents", "list_contracts", "download_document"})

    def test_download_rejects_external_or_arbitrary_paths(self):
        for path in ["https://elsewhere.test/file", "//elsewhere.test/file", "/etc/passwd",
                     "/erpv2/company/agent-read/closing-documents/1/documents/1/../../secrets",
                     "/erpv2/company/agent-read/closing-documents/1/documents/1?redirect=evil"]:
            with self.subTest(path=path), self.assertRaises(ValueError):
                module.save_document(path)

    @unittest.skipUnless(module.os.name == 'nt', 'Windows DPAPI only')
    def test_credentials_read_dpapi_without_logging_secret(self):
        fake = mock.Mock(stdout='{"login":"gpt","password":"secret"}')
        with mock.patch.object(module.pathlib.Path, 'is_file', return_value=True), \
             mock.patch.dict(module.os.environ, {"PLANEX_AGENT_CREDENTIAL_FILE": r"C:\private\credential.xml"}, clear=True), \
             mock.patch.object(module.subprocess, 'run', return_value=fake) as run:
            self.assertEqual(module.credentials(), ("gpt", "secret"))
        self.assertNotIn("secret", repr(run.call_args))
        self.assertIn("PLANEX_AGENT_CREDENTIAL_FILE", run.call_args.kwargs["env"])


if __name__ == "__main__":
    unittest.main()

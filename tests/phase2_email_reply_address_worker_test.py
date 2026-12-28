from __future__ import annotations

import importlib.util
import sys
import unittest
from pathlib import Path
from types import SimpleNamespace

ROOT = Path(__file__).resolve().parents[1]
WORKER_PATH = ROOT / "ops" / "network-email-replies.py"
SPEC = importlib.util.spec_from_file_location(
    "iarf_mailbox_worker_reply_address",
    WORKER_PATH,
)
if SPEC is None or SPEC.loader is None:
    raise RuntimeError("Unable to load the reply-address worker test module")
WORKER = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = WORKER
SPEC.loader.exec_module(WORKER)


class ReplyAddressWorkerTests(unittest.TestCase):
    def test_worker_has_no_live_iarf_mailbox_or_api_defaults(self):
        source = WORKER_PATH.read_text(encoding="utf-8")
        self.assertNotRegex(source, r'"[\w.+-]+@[\w-]+\.[a-z]{2,}"')
        self.assertNotRegex(source, r'"https?://[\w-]+\.[a-z.]{2,}')
        self.assertNotRegex(source, r'"/home/[a-z]')
        self.assertEqual(WORKER.DEFAULT_REVIEW_FOLDER, "Email Replies - Needs Review")

    def test_parser_normalizes_case_and_display_name(self):
        token = "ab" * 32
        self.assertEqual(
            WORKER.parse_reply_address(
                f'IARF <REPLY+{token}@EXAMPLE.ORG>', "example.org"
            ),
            f"reply+{token}@example.org",
        )

    def test_parser_accepts_issued_forty_character_tokens(self):
        token = "ab" * 20
        self.assertEqual(
            WORKER.parse_reply_address(f"reply+{token}@example.org", "example.org"),
            f"reply+{token}@example.org",
        )

    def test_parser_has_no_implicit_deployment_domain(self):
        token = "ab" * 32
        self.assertEqual(
            WORKER.parse_reply_address(f"reply+{token}@example.org"),
            "",
        )

    def test_parser_accepts_configured_legacy_domain_only(self):
        token = "cd" * 32
        self.assertEqual(
            WORKER.parse_reply_address(
                f"reply+{token}@legacy.example.org",
                "example.org, legacy.example.org",
            ),
            f"reply+{token}@legacy.example.org",
        )
        self.assertEqual(
            WORKER.parse_reply_address(f"reply+{token}@legacy.example.org"),
            "",
        )

    def test_custom_domain_configuration_does_not_implicitly_accept_iarf(self):
        token = "12" * 32
        accepted = "mail.example.org,legacy.example.org"
        self.assertEqual(
            WORKER.parse_reply_address(f"reply+{token}@mail.example.org", accepted),
            f"reply+{token}@mail.example.org",
        )
        self.assertEqual(
            WORKER.parse_reply_address(f"reply+{token}@example.org", accepted),
            "",
        )

    def test_parser_rejects_ambiguous_or_injected_values(self):
        token = "ef" * 32
        accepted = "example.org,legacy.example.org"
        self.assertEqual(
            WORKER.parse_reply_address(
                f"One <reply+{token}@legacy.example.org>,"
                f" Two <reply+{token}@legacy.example.org>",
                accepted,
            ),
            "",
        )
        self.assertEqual(
            WORKER.parse_reply_address(
                f"reply+{token}@legacy.example.org\r\nBcc: attacker@example.test",
                accepted,
            ),
            "",
        )

    def test_startup_validation_normalizes_current_and_accepted_domains(self):
        settings = {
            "imap_server": "imap.example.test",
            "imap_user": "reply@example.test",
            "imap_password": "mail-secret",
            "api_url": "https://dev.example.org/wp-json/iarf/v1/inbound-reply",
            "service_secret": "0123456789abcdef0123456789abcdef",
            "service_key_id": "mail-current",
            "reply_current_domain": "Mail.EXAMPLE.ORG.",
            "reply_accepted_domains": "legacy.example.org, LEGACY.EXAMPLE.ORG",
        }
        WORKER.validate_settings(settings)
        self.assertEqual(settings["reply_current_domain"], "mail.example.org")
        self.assertEqual(
            settings["reply_accepted_domains"],
            "mail.example.org,legacy.example.org",
        )

    def test_startup_validation_rejects_unsafe_domain(self):
        settings = {
            "imap_server": "imap.example.test",
            "imap_user": "reply@example.test",
            "imap_password": "mail-secret",
            "api_url": "https://dev.example.org/wp-json/iarf/v1/inbound-reply",
            "service_secret": "0123456789abcdef0123456789abcdef",
            "service_key_id": "mail-current",
            "reply_current_domain": "mail.example.org\r\nBcc: attacker@example.test",
        }
        with self.assertRaises(RuntimeError):
            WORKER.validate_settings(settings)

    def test_reply_target_uses_normalized_configured_domains(self):
        token = "01" * 32
        message = SimpleNamespace(
            to=[f"IARF <reply+{token}@LEGACY.EXAMPLE.ORG>"],
            cc=[],
        )
        self.assertEqual(
            WORKER.reply_target(message, "example.org,legacy.example.org"),
            f"reply+{token}@legacy.example.org",
        )

    def test_reply_target_rejects_multiple_distinct_capabilities(self):
        first = "01" * 32
        second = "02" * 32
        ambiguous = SimpleNamespace(
            to=[f"reply+{first}@example.org"],
            cc=[f"reply+{second}@example.org"],
        )
        duplicate = SimpleNamespace(
            to=[f"reply+{first}@example.org"],
            cc=[f"reply+{first}@example.org"],
        )
        self.assertEqual(WORKER.reply_target(ambiguous, "example.org"), "")
        self.assertEqual(
            WORKER.reply_target(duplicate, "example.org"),
            f"reply+{first}@example.org",
        )


if __name__ == "__main__":
    unittest.main()

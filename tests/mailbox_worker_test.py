from __future__ import annotations

import hashlib
import hmac
import importlib.util
import json
import re
import sys
import unittest
from email import policy
from email.parser import BytesParser
from pathlib import Path
from types import SimpleNamespace

WORKER_PATH = Path(__file__).resolve().parents[1] / "ops" / "network-email-replies.py"
FIXTURE_DIR = Path(__file__).resolve().parent / "fixtures" / "mailbox"
SPEC = importlib.util.spec_from_file_location("iarf_mailbox_worker", WORKER_PATH)
if SPEC is None or SPEC.loader is None:
    raise RuntimeError("Unable to load the mailbox worker test module")
WORKER = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = WORKER
SPEC.loader.exec_module(WORKER)


class FixtureQuotations:
    @staticmethod
    def extract_from_html(value):
        from lxml import html

        root = html.fromstring(value)
        for node in list(
            root.xpath(
                "//*[@type='cite' or "
                "contains(concat(' ', normalize-space(@class), ' '), "
                "' gmail_quote ') or "
                "contains(concat(' ', normalize-space(@class), ' '), "
                "' yahoo_quoted ') or "
                "@id='divRplyFwdMsg']"
            )
        ):
            node.drop_tree()
        return html.tostring(root, encoding="unicode")

    @staticmethod
    def extract_from_plain(value):
        return re.split(
            r"(?im)^on .{1,240} wrote:\s*$",
            value,
            maxsplit=1,
        )[0]


def preserve_signature(value):
    return value, None


def load_fixture(name: str):
    parsed = BytesParser(policy=policy.default).parsebytes(
        (FIXTURE_DIR / name).read_bytes()
    )
    text = ""
    html = ""
    attachments = []
    for part in parsed.walk():
        if part.is_multipart():
            continue
        disposition = part.get_content_disposition()
        if disposition == "attachment":
            attachments.append(part)
            continue
        content = part.get_content()
        if part.get_content_type() == "text/plain" and not text:
            text = str(content)
        elif part.get_content_type() == "text/html" and not html:
            html = str(content)

    headers = {key: parsed.get_all(key, []) for key in parsed}
    return SimpleNamespace(
        uid=name,
        headers=headers,
        to=[str(parsed.get("To", ""))],
        cc=[str(parsed.get("Cc", ""))] if parsed.get("Cc") else [],
        from_=str(parsed.get("From", "")),
        text=text,
        html=html,
        attachments=attachments,
    )


class MailboxWorkerSecurityTests(unittest.TestCase):
    def test_worker_uses_python_39_compatible_utc_timezone(self):
        source = WORKER_PATH.read_text(encoding="utf-8")

        self.assertNotIn("from datetime import UTC", source)
        self.assertIn("datetime.now(timezone.utc)", source)

    def test_request_signature_covers_exact_serialized_body(self):
        signing_key = "0123456789abcdef0123456789abcdef"
        timestamp = 1760000000
        nonce = "abcdefghijklmnopqrstuvwx"
        payload = {
            "address": f"reply+{'01' * 32}@example.org",
            "sender": "member@example.test",
            "text": "A reply",
            "source_id": f"email:{'02' * 32}",
        }

        body, headers = WORKER.build_signed_request(
            payload,
            signing_key,
            "mail-current",
            timestamp=timestamp,
            nonce=nonce,
        )
        self.assertEqual(
            body,
            json.dumps(
                payload,
                ensure_ascii=False,
                separators=(",", ":"),
            ).encode("utf-8"),
        )

        canonical = "\n".join(
            (
                "IARF-HMAC-V1",
                "inbound_email",
                "POST",
                "/iarf/v1/inbound-reply",
                str(timestamp),
                nonce,
                hashlib.sha256(body).hexdigest(),
            )
        ).encode("utf-8")
        expected = hmac.new(
            signing_key.encode(),
            canonical,
            hashlib.sha256,
        ).hexdigest()
        self.assertEqual(headers["X-IARF-Signature"], f"v1={expected}")
        self.assertEqual(headers["X-IARF-Key-Id"], "mail-current")

        changed_body, changed_headers = WORKER.build_signed_request(
            {**payload, "text": "A different reply"},
            signing_key,
            "mail-current",
            timestamp=timestamp,
            nonce=nonce,
        )
        self.assertNotEqual(body, changed_body)
        self.assertNotEqual(
            headers["X-IARF-Signature"],
            changed_headers["X-IARF-Signature"],
        )

    def test_versioned_plain_payload_contract_is_explicit(self):
        payload = WORKER.build_inbound_payload(
            f"reply+{'01' * 32}@example.org",
            "member@example.test",
            "A normalized reply",
            f"email:{'02' * 32}",
        )
        self.assertEqual(
            payload,
            {
                "address": f"reply+{'01' * 32}@example.org",
                "content_format": "plain",
                "parser_version": "mailbox-v2",
                "sender": "member@example.test",
                "text": "A normalized reply",
                "source_id": f"email:{'02' * 32}",
            },
        )

    def test_source_identifier_is_stable_and_does_not_expose_message_id(self):
        message = SimpleNamespace(
            uid="123",
            headers={"message-id": "<private-message-id@example.test>"},
        )
        first = WORKER.message_source_id(message, "reply@example.org")
        second = WORKER.message_source_id(message, "reply@example.org")
        self.assertEqual(first, second)
        self.assertRegex(first, r"^email:[a-f0-9]{64}$")
        self.assertNotIn("private-message-id", first)

    def test_reply_target_and_sender_use_opaque_capabilities(self):
        token = "ab" * 32
        message = SimpleNamespace(
            to=[f"IARF <reply+{token}@example.org>"],
            cc=[],
            from_="Member <MEMBER@example.test>",
        )
        self.assertEqual(
            WORKER.reply_target(message, "example.org"),
            f"reply+{token}@example.org",
        )
        self.assertEqual(WORKER.sender_address(message), "member@example.test")

        # Group emails name their Reply-To after the group, which mail
        # programs keep (decoded) in the To field of the reply.
        for name in (
            "Garden Committee (all 12 members)",
            "Zgromadzenie Ogólne (16 członków)",
        ):
            named = SimpleNamespace(
                to=[f"{name} <reply+{token}@example.org>"],
                cc=[],
                from_="member@example.test",
            )
            self.assertEqual(
                WORKER.reply_target(named, "example.org"),
                f"reply+{token}@example.org",
            )

        legacy = SimpleNamespace(
            to=[
                "reply+message_17_42_"
                "member36@example.org"
            ],
            cc=[],
            from_="member@example.test",
        )
        self.assertEqual(WORKER.reply_target(legacy, "example.org"), "")

    def test_application_responses_have_safe_delivery_dispositions(self):
        for status in (200, 400, 403, 404, 409, 410, 413, 415, 422):
            self.assertTrue(WORKER.response_is_terminal(status))
        for status in (425, 429, 500, 502, 503):
            self.assertFalse(WORKER.response_is_terminal(status))
        self.assertEqual(WORKER.response_disposition(200), "consumed")
        for status in (400, 413, 415):
            self.assertEqual(WORKER.response_disposition(status), "review")
        for status in (403, 404, 409, 410, 422):
            self.assertEqual(WORKER.response_disposition(status), "rejected")
        for status in (425, 429, 500, 502, 503):
            self.assertEqual(WORKER.response_disposition(status), "retry")

    def test_settings_reject_weak_secrets_and_unsafe_targets(self):
        valid = {
            "imap_server": "imap.example.test",
            "imap_user": "reply@example.test",
            "imap_password": "mail-secret",
            "api_url": "https://dev.example.org/wp-json/iarf/v1/inbound-reply",
            "service_secret": "0123456789abcdef0123456789abcdef",
            "service_key_id": "mail-current",
            "reply_current_domain": "mail.example.test",
        }
        WORKER.validate_settings(valid)

        with self.assertRaises(RuntimeError):
            WORKER.validate_settings({**valid, "service_secret": "short"})
        with self.assertRaises(RuntimeError):
            WORKER.validate_settings({**valid, "service_key_id": "../invalid"})
        with self.assertRaises(RuntimeError):
            WORKER.validate_settings(
                {
                    **valid,
                    "api_url": "https://attacker.example/wp-json/other",
                }
            )
        with self.assertRaises(RuntimeError):
            WORKER.validate_settings(
                {
                    **valid,
                    "api_url": (
                        "https://dev.example.org/wp-json/iarf/v1/"
                        "inbound-reply?redirect=1"
                    ),
                }
            )


class MailboxWorkerExtractionTests(unittest.TestCase):
    def test_html_quotation_extraction_registers_xpath_extension_before_use(self):
        from lxml import etree, html

        class TalonLikeQuotations:
            prefix = "iarfmg"
            namespace_uri = "urn:iarf:mailgun"

            def __init__(self):
                self.register_calls = 0

            def register_xpath_extensions(self):
                namespace = etree.FunctionNamespace(self.namespace_uri)
                namespace.prefix = self.prefix
                namespace["text_content"] = (
                    lambda context: context.context_node.xpath("string()").strip()
                )
                self.register_calls += 1

            def extract_from_html(self, value):
                root = html.fromstring(value)
                quoted = root.xpath(
                    "//*[starts-with(iarfmg:text_content(), 'From:')]"
                )
                for node in quoted:
                    node.drop_tree()
                return html.tostring(root, encoding="unicode")

            @staticmethod
            def extract_from_plain(value):
                return value

        quotations = TalonLikeQuotations()
        with self.assertRaises(etree.XPathEvalError):
            quotations.extract_from_html(
                "<div>Reply.</div><div><div>From: quoted@example.test</div></div>"
            )

        WORKER.ensure_quotation_xpath_extensions(quotations)
        WORKER.ensure_quotation_xpath_extensions(quotations)
        reply = WORKER.extract_reply(
            SimpleNamespace(
                text="",
                html=(
                    "<div>Reply.</div>"
                    "<div><div>From: quoted@example.test</div></div>"
                ),
            ),
            quotations,
            preserve_signature,
        )

        self.assertEqual(quotations.register_calls, 1)
        self.assertEqual(reply.text, "Reply.")

    def test_apple_html_reply_becomes_plain_text_without_mobile_footer(self):
        message = load_fixture("apple-mail-html-only.eml")
        reply = WORKER.extract_reply(
            message,
            FixtureQuotations,
            preserve_signature,
        )
        self.assertEqual(reply.source_format, "html")
        self.assertEqual(
            reply.text,
            "Good idea\nPlease plant them\nBen",
        )
        self.assertTrue(reply.quote_removed)
        self.assertTrue(reply.signature_removed)
        self.assertEqual(reply.flags, ())

    def test_empty_plain_alternative_falls_back_to_semantic_html(self):
        message = load_fixture("html-with-empty-plain.eml")
        reply = WORKER.extract_reply(
            message,
            FixtureQuotations,
            preserve_signature,
        )
        self.assertEqual(reply.source_format, "html")
        self.assertEqual(
            reply.text,
            "Please review the agenda (https://example.test/agenda).\n"
            "- Finance\n"
            "- Governance",
        )
        self.assertNotIn("Quoted notification", reply.text)

    def test_meaningful_plain_part_is_preferred_and_quote_removed(self):
        message = load_fixture("plain-with-quoted-thread.eml")
        reply = WORKER.extract_reply(
            message,
            FixtureQuotations,
            preserve_signature,
        )
        self.assertEqual(reply.source_format, "plain")
        self.assertEqual(reply.text, "Thursday works for me.\n\nAlex")
        self.assertTrue(reply.quote_removed)

    def test_plain_placeholder_does_not_hide_valid_html(self):
        message = SimpleNamespace(
            text="This message has no plain-text version.",
            html="<p>The real reply.</p>",
        )
        reply = WORKER.extract_reply(
            message,
            FixtureQuotations,
            preserve_signature,
        )
        self.assertEqual(reply.source_format, "html")
        self.assertEqual(reply.text, "The real reply.")

    def test_residual_html_in_plain_candidate_requires_review(self):
        candidate = WORKER.normalize_reply_candidate(
            "<html><body>Not actually plain</body></html>",
            "plain",
            FixtureQuotations,
            preserve_signature,
        )
        self.assertIn("residual_html", candidate.flags)
        with self.assertRaises(WORKER.ReplyExtractionError):
            WORKER.extract_reply(
                SimpleNamespace(
                    text="<html><body>Not actually plain</body></html>",
                    html="",
                ),
                FixtureQuotations,
                preserve_signature,
            )

    def test_raw_body_limit_is_applied_before_dom_parsing(self):
        with self.assertRaises(WORKER.ReplyExtractionError) as raised:
            WORKER.normalize_reply_candidate(
                "x" * (WORKER.MAX_RAW_BODY_BYTES + 1),
                "html",
                FixtureQuotations,
                preserve_signature,
            )
        self.assertEqual(raised.exception.reason, "oversize_html")

    def test_automatic_reply_headers_are_suppressed(self):
        message = load_fixture("automatic-reply.eml")
        self.assertEqual(
            WORKER.automatic_message_reason(message),
            "auto_submitted",
        )

    def test_review_quarantine_is_created_and_message_is_moved(self):
        calls = []

        class Folder:
            @staticmethod
            def exists(name):
                calls.append(("exists", name))
                return False

            @staticmethod
            def create(name):
                calls.append(("create", name))

        mailbox = SimpleNamespace(
            folder=Folder(),
            move=lambda uid, folder: calls.append(("move", uid, folder)),
        )
        WORKER.quarantine_message(mailbox, "42", "IARF Needs Review")
        self.assertEqual(
            calls,
            [
                ("exists", "IARF Needs Review"),
                ("create", "IARF Needs Review"),
                ("move", "42", "IARF Needs Review"),
            ],
        )


if __name__ == "__main__":
    unittest.main()

#!/usr/bin/env python3
"""Poll the Network reply mailbox and forward authenticated replies to WordPress."""

from __future__ import annotations

import hashlib
import hmac
import json
import os
import re
import secrets
import stat
import sys
import time
from contextlib import contextmanager, suppress
from dataclasses import dataclass
from datetime import datetime, timezone
from email.utils import parseaddr
from importlib import metadata
from pathlib import Path
from urllib.parse import urlsplit

DEFAULT_CONFIG_PATH = str(Path.home() / ".config" / "iarf-network-email-replies.env")
REST_ROUTE = "/iarf/v1/inbound-reply"
PARSER_VERSION = "mailbox-v2"
CONTENT_FORMAT = "plain"
DEFAULT_REVIEW_FOLDER = "Email Replies - Needs Review"
MAX_RAW_BODY_BYTES = 2_000_000
REQUIRED_RUNTIME_VERSIONS = {
    "imap-tools": "1.11.1",
    "lxml": "6.0.2",
    "requests": "2.32.5",
    "talon": "1.6.0",
}
REPLY_DOMAIN_LABEL = re.compile(r"^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$")
TERMINAL_RESPONSE_STATUSES = frozenset(
    {200, 400, 403, 404, 409, 410, 413, 415, 422}
)
PROTOCOL_REVIEW_STATUSES = frozenset({400, 413, 415})
PERMANENT_REJECTION_STATUSES = frozenset({403, 404, 409, 410, 422})
HTML_SHELL = re.compile(
    r"(?is)(?:<!doctype\s+html\b|<html\b|<body\b|"
    r"</(?:html|body|div|p|table|blockquote)\s*>)"
)
QUOTE_RESIDUE = re.compile(
    r"(?im)(?:^on .{1,240} wrote:\s*$|^[-_]{2,}\s*original message\s*[-_]{2,}\s*$|"
    r"^from:\s+.+\n(?:sent|date):\s+.+\n(?:to|recipient):\s+.+)"
)
PLAIN_PLACEHOLDER = re.compile(
    r"(?is)^\s*(?:this (?:message|email) (?:has|contains) no plain(?:-text| text) "
    r"(?:part|version)|view this (?:message|email) in (?:html|a browser))[\s.!]*$"
)
GENERATED_FOOTER = re.compile(
    r"(?i)^(?:"
    r"sent from my (?:iphone|ipad|ipod|android(?: device)?)|"
    r"get outlook for (?:ios|android)|"
    r"sent from (?:mail|outlook) for windows|"
    r"envoy[ée] de mon (?:iphone|ipad)|"
    r"gesendet von meinem (?:iphone|ipad)|"
    r"enviado desde mi (?:iphone|ipad)|"
    r"inviato da (?:iphone|ipad)|"
    r"wysłano z (?:iphone|ipada|urządzenia android)"
    r")\s*[.!]?\s*$"
)
REMOVED_HTML_TAGS = frozenset(
    {
        "head",
        "link",
        "meta",
        "noscript",
        "script",
        "style",
        "svg",
        "title",
    }
)
BLOCK_TAGS = frozenset(
    {
        "address",
        "article",
        "aside",
        "blockquote",
        "dd",
        "div",
        "dl",
        "dt",
        "fieldset",
        "figcaption",
        "figure",
        "footer",
        "form",
        "h1",
        "h2",
        "h3",
        "h4",
        "h5",
        "h6",
        "header",
        "main",
        "nav",
        "ol",
        "p",
        "pre",
        "section",
        "table",
        "tbody",
        "tfoot",
        "thead",
        "tr",
        "ul",
    }
)


def ensure_quotation_xpath_extensions(quotations) -> None:
    """Register Talon's HTML quotation XPath functions once when available."""
    marker = "_iarf_xpath_extensions_registered"
    if getattr(quotations, marker, False):
        return

    register = getattr(quotations, "register_xpath_extensions", None)
    if not callable(register):
        return

    register()
    with suppress(AttributeError, TypeError):
        setattr(quotations, marker, True)


class ReplyExtractionError(RuntimeError):
    """A reply cannot be published without manual review."""

    def __init__(self, reason: str, diagnostics: dict[str, object] | None = None):
        super().__init__(reason)
        self.reason = reason
        self.diagnostics = diagnostics or {}


@dataclass(frozen=True)
class ReplyCandidate:
    text: str
    source_format: str
    raw_chars: int
    quoted_chars: int
    output_chars: int
    quote_removed: bool
    signature_removed: bool
    flags: tuple[str, ...]


def log_event(event: str, **fields: object) -> None:
    """Emit body-free JSON logs suitable for correlation and alerting."""
    record = {
        "time": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "event": event,
        "parser_version": PARSER_VERSION,
    }
    record.update(fields)
    print(
        json.dumps(
            record,
            ensure_ascii=True,
            separators=(",", ":"),
            sort_keys=True,
        ),
        flush=True,
    )


def runtime_dependency_mismatches() -> dict[str, str]:
    mismatches: dict[str, str] = {}
    for package, expected in REQUIRED_RUNTIME_VERSIONS.items():
        try:
            actual = metadata.version(package)
        except metadata.PackageNotFoundError:
            actual = "missing"
        if actual != expected:
            mismatches[package] = actual
    return mismatches


def read_config(path: str) -> dict[str, str]:
    config_path = Path(path)
    if not config_path.exists():
        return {}

    if os.name == "posix":
        mode = stat.S_IMODE(config_path.stat().st_mode)
        if mode & 0o077:
            raise RuntimeError("Reply worker configuration must use mode 0600")

    values: dict[str, str] = {}
    with config_path.open(encoding="utf-8") as config_file:
        for raw_line in config_file:
            line = raw_line.strip()
            if not line or line.startswith("#"):
                continue
            key, separator, value = line.partition("=")
            if separator and key:
                values[key.strip()] = value.strip()
    return values


def load_settings(environment: dict[str, str] | None = None) -> dict[str, str]:
    environment = os.environ if environment is None else environment
    config_path = environment.get("IARF_REPLY_CONFIG", DEFAULT_CONFIG_PATH)
    configured = read_config(config_path)

    def setting(name: str, default: str = "") -> str:
        return environment.get(name) or configured.get(name) or default

    settings = {
        "imap_server": setting("IARF_REPLY_IMAP_SERVER"),
        "imap_user": setting("IARF_REPLY_IMAP_USER"),
        "imap_password": setting("IARF_REPLY_IMAP_PASS"),
        "api_url": setting("IARF_REPLY_API_URL"),
        "service_secret": setting("IARF_INBOUND_EMAIL_SERVICE_SECRET"),
        "service_key_id": setting("IARF_INBOUND_EMAIL_SERVICE_KEY_ID"),
        "reply_current_domain": setting(
            "IARF_EMAIL_REPLY_CURRENT_DOMAIN",
        ),
        "reply_accepted_domains": setting("IARF_EMAIL_REPLY_ACCEPTED_DOMAINS"),
        "review_folder": setting(
            "IARF_REPLY_REVIEW_FOLDER",
            DEFAULT_REVIEW_FOLDER,
        ),
        "lock_path": setting(
            "IARF_REPLY_LOCK_PATH",
            str(Path(config_path).with_suffix(".lock")),
        ),
    }
    validate_settings(settings)
    return settings


def validate_settings(settings: dict[str, str]) -> None:
    for required in (
        "imap_server",
        "imap_user",
        "imap_password",
        "api_url",
        "service_secret",
        "service_key_id",
        "reply_current_domain",
        "reply_accepted_domains",
    ):
        settings.setdefault(required, "")
    settings.setdefault("review_folder", DEFAULT_REVIEW_FOLDER)
    settings.setdefault(
        "lock_path",
        (
            str(Path(DEFAULT_CONFIG_PATH).with_suffix(".lock"))
            if os.name == "posix"
            else str(Path.cwd() / ".network-email-replies.lock")
        ),
    )
    if not re.fullmatch(
        r"[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?",
        settings["imap_server"],
    ):
        raise RuntimeError("IARF_REPLY_IMAP_SERVER is not configured safely")
    if (
        not settings["imap_user"]
        or len(settings["imap_user"]) > 320
        or any(
            ord(character) < 32 or ord(character) == 127
            for character in settings["imap_user"]
        )
    ):
        raise RuntimeError("IARF_REPLY_IMAP_USER is not configured safely")
    if not settings["imap_password"]:
        raise RuntimeError("IARF_REPLY_IMAP_PASS is not configured")
    if len(settings["service_secret"].encode("utf-8")) < 32:
        raise RuntimeError(
            "IARF_INBOUND_EMAIL_SERVICE_SECRET must contain at least 32 bytes"
        )
    if not re.fullmatch(r"[A-Za-z0-9_.:-]{1,128}", settings["service_key_id"]):
        raise RuntimeError(
            "IARF_INBOUND_EMAIL_SERVICE_KEY_ID is not configured safely"
        )
    if (
        not settings["review_folder"]
        or len(settings["review_folder"]) > 128
        or any(ord(character) < 32 for character in settings["review_folder"])
    ):
        raise RuntimeError("IARF_REPLY_REVIEW_FOLDER is not configured safely")

    current_domain = normalize_reply_domain(
        settings.get("reply_current_domain", "")
    )
    accepted_domains = normalize_reply_domains(
        current_domain,
        settings.get("reply_accepted_domains", ""),
    )
    settings["reply_current_domain"] = current_domain
    settings["reply_accepted_domains"] = ",".join(accepted_domains)

    parsed = urlsplit(settings["api_url"])
    local_http = parsed.scheme == "http" and parsed.hostname in {
        "127.0.0.1",
        "localhost",
        "::1",
    }
    if (
        (parsed.scheme != "https" and not local_http)
        or not parsed.hostname
        or parsed.username
        or parsed.password
        or parsed.query
        or parsed.fragment
        or not parsed.path.endswith("/wp-json/iarf/v1/inbound-reply")
    ):
        raise RuntimeError(
            "IARF_REPLY_API_URL must target the WordPress inbound-reply endpoint"
        )

    lock_path = Path(settings["lock_path"])
    if not lock_path.is_absolute() or lock_path.name in {"", ".", ".."}:
        raise RuntimeError("IARF_REPLY_LOCK_PATH must be an absolute file path")


def normalize_reply_domain(value: object) -> str:
    if not isinstance(value, str):
        raise RuntimeError("IARF_EMAIL_REPLY_CURRENT_DOMAIN is not configured safely")
    domain = value.strip().lower().rstrip(".")
    if (
        not domain
        or len(domain) > 253
        or any(ord(character) < 32 or ord(character) == 127 for character in domain)
    ):
        raise RuntimeError("IARF email reply domain is not configured safely")
    labels = domain.split(".")
    if any(
        not label or len(label) > 63 or not REPLY_DOMAIN_LABEL.fullmatch(label)
        for label in labels
    ):
        raise RuntimeError("IARF email reply domain is not configured safely")
    return domain


def normalize_reply_domains(current: str, configured: object) -> list[str]:
    domains = [current]
    if isinstance(configured, str):
        candidates = [item for item in configured.split(",") if item.strip()]
    elif isinstance(configured, (list, tuple)):
        candidates = list(configured)
    elif configured in (None, ""):
        candidates = []
    else:
        raise RuntimeError("IARF_EMAIL_REPLY_ACCEPTED_DOMAINS is not configured safely")
    for candidate in candidates:
        domain = normalize_reply_domain(candidate)
        if domain not in domains:
            domains.append(domain)
    return domains


def parse_reply_address(value: object, accepted_domains: object = None) -> str:
    if not isinstance(value, str):
        return ""
    raw = value.strip()
    if (
        not raw
        or any(ord(character) < 32 or ord(character) == 127 for character in raw)
        or "," in raw
        or ";" in raw
    ):
        return ""
    if "<" in raw or ">" in raw:
        if raw.count("<") != 1 or raw.count(">") != 1:
            return ""
        display, separator, mailbox = raw.partition("<")
        if not separator or not mailbox.endswith(">") or not display.strip():
            return ""
        mailbox = mailbox[:-1].strip()
    else:
        mailbox = raw
    match = re.fullmatch(
        r"reply\+((?:[a-f0-9]{40}|[a-f0-9]{64}))@([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)",
        mailbox,
        re.IGNORECASE,
    )
    if not match:
        return ""
    token = match.group(1).lower()
    try:
        domain = normalize_reply_domain(match.group(2))
        if accepted_domains is None:
            domains = []
        elif isinstance(accepted_domains, str):
            domains = [
                normalize_reply_domain(item)
                for item in accepted_domains.split(",")
                if item.strip()
            ]
        elif isinstance(accepted_domains, (list, tuple)):
            domains = [normalize_reply_domain(item) for item in accepted_domains]
        else:
            return ""
    except RuntimeError:
        return ""
    if domain not in domains:
        return ""
    return f"reply+{token}@{domain}"


@contextmanager
def worker_lock(path: str):
    """Prevent overlapping cron runs without sharing locks across environments."""
    if os.name != "posix":
        yield True
        return

    import fcntl

    lock_path = Path(path)
    lock_path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    descriptor = os.open(
        lock_path,
        os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0),
        0o600,
    )
    locked = False
    try:
        os.fchmod(descriptor, 0o600)
        try:
            fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
            locked = True
        except BlockingIOError:
            yield False
            return
        os.ftruncate(descriptor, 0)
        os.write(descriptor, str(os.getpid()).encode("ascii"))
        yield True
    finally:
        if locked:
            fcntl.flock(descriptor, fcntl.LOCK_UN)
        os.close(descriptor)


def canonical_signature_payload(
    body: bytes,
    timestamp: int,
    nonce: str,
    *,
    scope: str = "inbound_email",
    method: str = "POST",
    path: str = REST_ROUTE,
) -> bytes:
    body_hash = hashlib.sha256(body).hexdigest()
    canonical = "\n".join(
        (
            "IARF-HMAC-V1",
            re.sub(r"[^a-z0-9_-]", "", scope.lower()),
            method.upper(),
            path,
            str(int(timestamp)),
            nonce,
            body_hash,
        )
    )
    return canonical.encode("utf-8")


def build_signed_request(
    payload: dict[str, str],
    service_secret: str,
    service_key_id: str,
    *,
    timestamp: int | None = None,
    nonce: str | None = None,
) -> tuple[bytes, dict[str, str]]:
    body = json.dumps(
        payload,
        ensure_ascii=False,
        separators=(",", ":"),
    ).encode("utf-8")
    timestamp = int(time.time()) if timestamp is None else int(timestamp)
    nonce = secrets.token_urlsafe(24) if nonce is None else nonce
    signature = hmac.new(
        service_secret.encode("utf-8"),
        canonical_signature_payload(body, timestamp, nonce),
        hashlib.sha256,
    ).hexdigest()
    headers = {
        "Content-Type": "application/json",
        "X-IARF-Timestamp": str(timestamp),
        "X-IARF-Nonce": nonce,
        "X-IARF-Key-Id": service_key_id,
        "X-IARF-Signature": f"v1={signature}",
        "X-IARF-Correlation-ID": f"mail-{nonce[:24]}",
    }
    return body, headers


def build_inbound_payload(
    address: str,
    sender: str,
    text: str,
    source_id: str,
) -> dict[str, str]:
    return {
        "address": address,
        "content_format": CONTENT_FORMAT,
        "parser_version": PARSER_VERSION,
        "sender": sender,
        "text": text,
        "source_id": source_id,
    }


def message_source_id(message, imap_user: str) -> str:
    headers = getattr(message, "headers", {}) or {}
    message_id = headers.get("message-id") or headers.get("Message-ID") or ""
    if isinstance(message_id, (list, tuple)):
        message_id = message_id[0] if message_id else ""
    identity = str(message_id).strip() or f"{imap_user}|uid:{message.uid}"
    return "email:" + hashlib.sha256(identity.encode("utf-8")).hexdigest()


def reply_target(message, accepted_domains: object = None) -> str:
    matches: set[str] = set()
    for candidate in list(message.to or []) + list(message.cc or []):
        address = parse_reply_address(candidate, accepted_domains)
        if address:
            matches.add(address)
    return next(iter(matches)) if len(matches) == 1 else ""


def sender_address(message) -> str:
    address = parseaddr(str(getattr(message, "from_", "") or ""))[1].lower()
    if len(address) > 254:
        return ""
    return address if re.fullmatch(r"[^@\s]+@[^@\s]+", address) else ""


def header_value(message, name: str) -> str:
    headers = getattr(message, "headers", {}) or {}
    for key, value in headers.items():
        if str(key).lower() != name.lower():
            continue
        if isinstance(value, (list, tuple)):
            value = value[0] if value else ""
        return str(value or "").strip()
    return ""


def automatic_message_reason(message) -> str:
    auto_submitted = header_value(message, "Auto-Submitted").lower()
    if auto_submitted and auto_submitted != "no":
        return "auto_submitted"
    if header_value(message, "X-Autoreply") or header_value(
        message,
        "X-Autorespond",
    ):
        return "auto_response_header"
    auto_response_suppress = header_value(
        message,
        "X-Auto-Response-Suppress",
    ).lower()
    if auto_response_suppress and auto_response_suppress != "none":
        return "auto_response_suppress"
    content_type = header_value(message, "Content-Type").lower()
    if "multipart/report" in content_type or "message/delivery-status" in content_type:
        return "delivery_report"
    sender = sender_address(message)
    if sender and re.match(r"^(?:mailer-daemon|postmaster)@", sender):
        return "delivery_sender"
    return ""


def _local_name(node) -> str:
    from lxml import etree

    return (
        etree.QName(node).localname.lower()
        if isinstance(getattr(node, "tag", None), str)
        else ""
    )


def _normalize_plain_whitespace(value: str) -> str:
    value = (
        str(value or "")
        .replace("\r\n", "\n")
        .replace("\r", "\n")
        .replace("\u00a0", " ")
        .replace("\u200b", "")
        .replace("\ufeff", "")
    )
    lines = []
    for raw_line in value.split("\n"):
        line = re.sub(r"[^\S\n]+", " ", raw_line).strip()
        lines.append(line)
    value = "\n".join(lines)
    value = re.sub(r"\n{3,}", "\n\n", value)
    return value.strip()


def _remove_html_noise(root) -> None:
    for node in list(root.iter()):
        tag = _local_name(node)
        style = str(node.get("style", "") or "").lower()
        hidden = (
            node.get("hidden") is not None
            or str(node.get("aria-hidden", "")).lower() == "true"
            or "display:none" in style.replace(" ", "")
            or "visibility:hidden" in style.replace(" ", "")
        )
        classes = {
            part.lower()
            for part in str(node.get("class", "") or "").split()
            if part
        }
        node_id = str(node.get("id", "") or "").lower()
        quoted_container = (
            str(node.get("type", "") or "").lower() == "cite"
            or "gmail_quote" in classes
            or "yahoo_quoted" in classes
            or node_id in {"divrplyfwdmsg", "replyforwardmessage"}
        )
        if (
            (tag in REMOVED_HTML_TAGS or hidden or quoted_container)
            and node.getparent() is not None
        ):
            node.tail = None
            node.drop_tree()

    # Apple Mail inserts this marker immediately before its generated footer.
    # Keep authored text in the containing block but remove the marker and every
    # generated sibling after it.
    for marker in list(root.xpath("//*[@id]")):
        if str(marker.get("id", "") or "").lower() != (
            "linebreakatbeginningofsignature"
        ):
            continue
        parent = marker.getparent()
        if parent is None:
            continue
        for sibling in list(parent)[parent.index(marker) + 1 :]:
            sibling.tail = None
            sibling.drop_tree()
        marker.tail = None
        marker.drop_tree()


def html_to_plain(value: str) -> str:
    """Convert an already de-quoted HTML reply into semantic plain text."""
    from lxml import html

    try:
        root = html.fromstring(str(value or ""))
    except (TypeError, ValueError) as error:
        raise ReplyExtractionError("invalid_html") from error

    _remove_html_noise(root)
    pieces: list[str] = []

    def newline() -> None:
        if not pieces or not pieces[-1].endswith("\n"):
            pieces.append("\n")

    def render(node) -> None:
        tag = _local_name(node)
        if tag in BLOCK_TAGS:
            newline()
        if tag == "li":
            newline()
            pieces.append("- ")
        elif tag in {"td", "th"} and node.getprevious() is not None:
            pieces.append("\t")

        if node.text:
            pieces.append(node.text)

        for child in node:
            child_tag = _local_name(child)
            if child_tag == "br":
                newline()
            else:
                render(child)
            if child.tail:
                pieces.append(child.tail)

        if tag == "a":
            href = str(node.get("href", "") or "").strip()
            parsed = urlsplit(href)
            visible = _normalize_plain_whitespace("".join(node.itertext()))
            if (
                parsed.scheme.lower() in {"http", "https"}
                and parsed.netloc
                and href not in visible
            ):
                pieces.append(f" ({href})")
        if tag in BLOCK_TAGS or tag == "li":
            newline()

    render(root)
    return _normalize_plain_whitespace("".join(pieces))


def strip_generated_footer(value: str) -> tuple[str, bool]:
    lines = str(value or "").splitlines()
    for index, line in enumerate(lines):
        if GENERATED_FOOTER.fullmatch(line.strip()):
            return _normalize_plain_whitespace("\n".join(lines[:index])), True
    return _normalize_plain_whitespace(value), False


def reply_quality_flags(value: str) -> tuple[str, ...]:
    flags: list[str] = []
    encoded = value.encode("utf-8")
    if not value:
        flags.append("empty")
    if len(encoded) > 20000:
        flags.append("oversize")
    if value.count("\n") > 1000:
        flags.append("too_many_lines")
    if any(
        ord(character) < 32 and character not in {"\n", "\t"}
        for character in value
    ):
        flags.append("control_character")
    if HTML_SHELL.search(value):
        flags.append("residual_html")
    if QUOTE_RESIDUE.search(value):
        flags.append("quote_residue")
    if PLAIN_PLACEHOLDER.fullmatch(value):
        flags.append("placeholder")
    return tuple(flags)


def normalize_reply_candidate(
    raw_value: str,
    source_format: str,
    quotations,
    signature_extractor,
) -> ReplyCandidate:
    raw_value = str(raw_value or "")
    if not raw_value.strip():
        raise ReplyExtractionError(f"empty_{source_format}")
    if len(raw_value.encode("utf-8")) > MAX_RAW_BODY_BYTES:
        raise ReplyExtractionError(f"oversize_{source_format}")

    structural_quote_removed = False
    structural_signature_removed = False
    if source_format == "html":
        reply_only = quotations.extract_from_html(raw_value)
        structural_quote_removed = bool(
            re.search(
                r"(?is)(?:<blockquote\b[^>]*\btype\s*=\s*['\"]?cite|"
                r"\bclass\s*=\s*['\"][^'\"]*\b(?:gmail_quote|yahoo_quoted)\b|"
                r"\bid\s*=\s*['\"]?(?:divRplyFwdMsg|replyForwardMessage)\b)",
                str(reply_only or ""),
            )
        )
        structural_signature_removed = bool(
            re.search(
                r"(?is)\bid\s*=\s*['\"]?lineBreakAtBeginningOfSignature\b",
                str(reply_only or ""),
            )
        )
        plain_reply = html_to_plain(reply_only or "")
    elif source_format == "plain":
        reply_only = quotations.extract_from_plain(raw_value)
        plain_reply = _normalize_plain_whitespace(reply_only or "")
    else:
        raise ValueError("Unsupported reply source format")

    before_signature = plain_reply
    signature_body, signature = signature_extractor(before_signature)
    signature_body = _normalize_plain_whitespace(signature_body or "")
    if not signature_body and before_signature:
        signature_body = before_signature
        signature = None
    clean_reply, footer_removed = strip_generated_footer(signature_body)
    flags = reply_quality_flags(clean_reply)
    return ReplyCandidate(
        text=clean_reply,
        source_format=source_format,
        raw_chars=len(raw_value),
        quoted_chars=len(str(reply_only or "")),
        output_chars=len(clean_reply),
        quote_removed=(
            len(str(reply_only or "")) < len(raw_value)
            or structural_quote_removed
        ),
        signature_removed=(
            bool(signature)
            or footer_removed
            or structural_signature_removed
        ),
        flags=flags,
    )


def extract_reply(message, quotations, signature_extractor) -> ReplyCandidate:
    candidates: list[ReplyCandidate] = []
    diagnostics: dict[str, object] = {}
    for source_format, raw_value in (
        ("plain", getattr(message, "text", "") or ""),
        ("html", getattr(message, "html", "") or ""),
    ):
        if not str(raw_value).strip():
            diagnostics[f"{source_format}_state"] = "missing"
            continue
        try:
            candidate = normalize_reply_candidate(
                raw_value,
                source_format,
                quotations,
                signature_extractor,
            )
        except (ReplyExtractionError, UnicodeError, ValueError) as error:
            diagnostics[f"{source_format}_state"] = getattr(
                error,
                "reason",
                type(error).__name__,
            )
            continue
        diagnostics[f"{source_format}_flags"] = list(candidate.flags)
        diagnostics[f"{source_format}_output_chars"] = candidate.output_chars
        if not candidate.flags:
            candidates.append(candidate)

    if not candidates:
        raise ReplyExtractionError("no_acceptable_candidate", diagnostics)

    # A meaningful text/plain part remains the safest representation. HTML is
    # selected only when plain text is absent, a placeholder, or fails quality
    # checks, preventing empty alternative parts from hiding real content.
    candidates.sort(
        key=lambda candidate: (
            candidate.source_format != "plain",
            -candidate.output_chars,
        )
    )
    return candidates[0]


def quarantine_message(mailbox, uid, folder: str) -> None:
    if not mailbox.folder.exists(folder):
        mailbox.folder.create(folder)
    moved = mailbox.move(uid, folder)
    if moved is False:
        raise RuntimeError("Mailbox item could not be moved to review")


def response_is_terminal(status_code: int) -> bool:
    return int(status_code) in TERMINAL_RESPONSE_STATUSES


def response_disposition(status_code: int) -> str:
    status_code = int(status_code)
    if status_code == 200:
        return "consumed"
    if status_code in PROTOCOL_REVIEW_STATUSES:
        return "review"
    if status_code in PERMANENT_REJECTION_STATUSES:
        return "rejected"
    return "retry"


def process_inbox() -> int:
    try:
        settings = load_settings()
    except (OSError, RuntimeError) as error:
        log_event("configuration_error", reason=type(error).__name__)
        return 1

    # Optional runtime dependencies stay out of the import path so signing
    # helpers can be tested with the Python standard library alone.
    try:
        import lxml
        import requests
        from imap_tools import AND, MailBox
        from talon import quotations
        from talon.signature.bruteforce import extract_signature
        ensure_quotation_xpath_extensions(quotations)
    except ImportError as error:
        log_event("dependency_error", package=error.name or "unknown")
        return 1

    dependency_mismatches = runtime_dependency_mismatches()
    if dependency_mismatches:
        log_event(
            "dependency_version_mismatch",
            installed=dependency_mismatches,
        )
        return 1

    with worker_lock(settings["lock_path"]) as acquired:
        if not acquired:
            log_event("worker_overlap_skipped")
            return 0

        retryable_failure = False
        log_event(
            "worker_started",
            lxml_version=getattr(lxml, "__version__", "unknown"),
        )
        try:
            with MailBox(settings["imap_server"]).login(
                settings["imap_user"],
                settings["imap_password"],
            ) as mailbox:
                for message in mailbox.fetch(AND(seen=False), mark_seen=False):
                    uid = str(message.uid)
                    source_id = message_source_id(message, settings["imap_user"])
                    source_ref = source_id.removeprefix("email:")[:12]
                    log_event(
                        "mailbox_item_started",
                        uid=uid,
                        source_ref=source_ref,
                    )
                    target_address = reply_target(
                        message,
                        settings["reply_accepted_domains"],
                    )
                    if not target_address:
                        log_event(
                            "mailbox_item_ignored",
                            uid=uid,
                            reason="invalid_reply_target",
                        )
                        mailbox.flag(message.uid, "\\Seen", True)
                        continue

                    automatic_reason = automatic_message_reason(message)
                    if automatic_reason:
                        log_event(
                            "mailbox_item_suppressed",
                            uid=uid,
                            source_ref=source_ref,
                            reason=automatic_reason,
                        )
                        mailbox.flag(message.uid, "\\Seen", True)
                        continue

                    sender = sender_address(message)
                    if not sender:
                        log_event(
                            "mailbox_item_ignored",
                            uid=uid,
                            source_ref=source_ref,
                            reason="invalid_sender",
                        )
                        mailbox.flag(message.uid, "\\Seen", True)
                        continue

                    try:
                        reply = extract_reply(
                            message,
                            quotations,
                            extract_signature,
                        )
                    except ReplyExtractionError as error:
                        try:
                            quarantine_message(
                                mailbox,
                                message.uid,
                                settings["review_folder"],
                            )
                            log_event(
                                "mailbox_item_needs_review",
                                uid=uid,
                                source_ref=source_ref,
                                reason=error.reason,
                                diagnostics=error.diagnostics,
                            )
                        except Exception as quarantine_error:
                            retryable_failure = True
                            log_event(
                                "mailbox_item_review_failed",
                                uid=uid,
                                source_ref=source_ref,
                                reason=type(quarantine_error).__name__,
                            )
                        continue
                    except Exception as error:
                        retryable_failure = True
                        log_event(
                            "mailbox_item_extraction_failed",
                            uid=uid,
                            source_ref=source_ref,
                            reason=type(error).__name__,
                        )
                        continue

                    attachment_count = len(
                        getattr(message, "attachments", []) or []
                    )
                    log_event(
                        "mailbox_item_extracted",
                        uid=uid,
                        source_ref=source_ref,
                        source_format=reply.source_format,
                        raw_chars=reply.raw_chars,
                        quoted_chars=reply.quoted_chars,
                        output_chars=reply.output_chars,
                        quote_removed=reply.quote_removed,
                        signature_removed=reply.signature_removed,
                        attachment_count=attachment_count,
                    )

                    payload = build_inbound_payload(
                        target_address,
                        sender,
                        reply.text,
                        source_id,
                    )
                    body, headers = build_signed_request(
                        payload,
                        settings["service_secret"],
                        settings["service_key_id"],
                    )

                    try:
                        response = requests.post(
                            settings["api_url"],
                            data=body,
                            headers=headers,
                            timeout=(3.05, 10),
                            allow_redirects=False,
                        )
                    except requests.exceptions.RequestException as error:
                        retryable_failure = True
                        log_event(
                            "wordpress_request_retryable",
                            uid=uid,
                            source_ref=source_ref,
                            reason=type(error).__name__,
                        )
                        continue

                    status = int(response.status_code)
                    error_code = ""
                    try:
                        response_data = response.json()
                        if isinstance(response_data, dict):
                            error_code = re.sub(
                                r"[^a-z0-9_-]",
                                "",
                                str(response_data.get("code", "")).lower(),
                            )[:80]
                    except (TypeError, ValueError):
                        pass

                    disposition = response_disposition(status)
                    if disposition == "consumed":
                        mailbox.flag(message.uid, "\\Seen", True)
                        log_event(
                            "mailbox_item_consumed",
                            uid=uid,
                            source_ref=source_ref,
                            status=status,
                        )
                    elif disposition == "review":
                        try:
                            quarantine_message(
                                mailbox,
                                message.uid,
                                settings["review_folder"],
                            )
                            log_event(
                                "mailbox_item_needs_review",
                                uid=uid,
                                source_ref=source_ref,
                                reason="wordpress_protocol_rejection",
                                status=status,
                                error_code=error_code,
                            )
                        except Exception as quarantine_error:
                            retryable_failure = True
                            log_event(
                                "mailbox_item_review_failed",
                                uid=uid,
                                source_ref=source_ref,
                                status=status,
                                reason=type(quarantine_error).__name__,
                            )
                    elif disposition == "rejected":
                        mailbox.flag(message.uid, "\\Seen", True)
                        log_event(
                            "mailbox_item_rejected",
                            uid=uid,
                            source_ref=source_ref,
                            status=status,
                            error_code=error_code,
                        )
                    else:
                        retryable_failure = True
                        log_event(
                            "wordpress_request_retryable",
                            uid=uid,
                            source_ref=source_ref,
                            status=status,
                            error_code=error_code,
                        )
        except Exception as error:
            log_event("mailbox_processing_failed", reason=type(error).__name__)
            return 1

        log_event("worker_finished", retryable_failure=retryable_failure)
        return 1 if retryable_failure else 0


if __name__ == "__main__":
    sys.exit(process_inbox())

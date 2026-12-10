"""Pure provenance checks for the EXISTING collector. No network, polling or writes."""
import re
import hashlib

SOURCE_BOT_ID = 8923779519
PROTOCOL = re.compile(r"KOTLOV_DOT_V1 (customer_message|supplier_reply|manual_review) DOT-([1-9][0-9]*)\r?\n(https://kotlov\.by/admin/crm-mail-threads/([1-9][0-9]*)\?dot_task=([1-9][0-9]*))\n?")


def classify_dot_message(message, bound_chat_id):
    text = message.get("text", "")
    if not isinstance(text, str) or not text.startswith("KOTLOV_DOT_V1"):
        return None
    sender = message.get("from") or {}
    chat = message.get("chat") or {}
    if type(bound_chat_id) is not int or bound_chat_id >= 0 or type(chat.get("id")) is not int or chat["id"] != bound_chat_id or chat.get("type") not in {"group", "supergroup"}:
        return {"trusted": False, "reason": "group_not_verified"}
    if type(sender.get("id")) is not int or sender["id"] != SOURCE_BOT_ID or sender.get("is_bot") is not True or message.get("forward_origin") or message.get("sender_chat"):
        return {"trusted": False, "reason": "sender_not_verified"}
    match = PROTOCOL.fullmatch(text) if len(text) <= 512 else None
    if not match or match[2] != match[5] or any(int(match[n]) > 9223372036854775807 for n in (2, 4, 5)):
        return {"trusted": False, "reason": "invalid_dot_protocol"}
    return {"trusted": True, "event_type": match[1], "task_id": int(match[2]), "thread_id": int(match[4]), "url": match[3]}


def annotate_dot_message(row, message, bound_chat_id):
    """Keep the old buffer fields; only fresh raw events can receive trust metadata."""
    result = dict(row)
    result.update(chat_id=(message.get("chat") or {}).get("id"), sender_id=(message.get("from") or {}).get("id"), sender_is_bot=(message.get("from") or {}).get("is_bot") is True)
    # Capture from the fresh raw Message only; never reconstruct from author/history.
    sender = message.get("from") or {}
    chat = message.get("chat") or {}
    result["telegram_source"] = {
        "version": 1, "sender_id": sender.get("id"), "sender_is_bot": sender.get("is_bot") is True,
        "chat_id": chat.get("id"), "chat_type": chat.get("type"),
        "forwarded": bool(message.get("forward_origin")), "sender_chat": bool(message.get("sender_chat")),
        "message_id": message.get("message_id"), "date": message.get("date"),
        "text_sha256": hashlib.sha256(message.get("text", "").encode()).hexdigest(),
    }
    signal = classify_dot_message(message, bound_chat_id)
    if signal is not None:
        result["dot_signal"] = signal
    return result

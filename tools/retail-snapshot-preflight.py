#!/usr/bin/env python3
"""Offline A2 screening of a retailer-provided CSV; never imports or publishes."""
import argparse
import csv
from datetime import datetime, timezone, timedelta
from decimal import Decimal, InvalidOperation
import hashlib
import io
import json
from pathlib import Path
import re
import unicodedata

PILOT = {
    "egg": "count", "milk": "l", "butter": "kg", "cream": "kg",
    "flour": "kg", "sugar": "kg", "oil": "l", "rice": "kg",
    "whitecheese": "kg", "yogurt": "kg", "chicken": "kg", "tomatopaste": "kg",
}
FIELDS = (
    "ingredient_key", "vendor_id", "vendor_name", "city", "product_id", "title",
    "brand", "package_quantity", "package_unit", "currency", "regular_price",
    "selling_price", "stock_qty", "observed_at", "retail_price_confirmed",
    "evidence_ref", "permission_ref",
)
MAX_BYTES = 2 * 1024 * 1024
MAX_ROWS = 2500
NUM = re.compile(r"[0-9]+(?:\.[0-9]{1,6})?\Z")
ID = re.compile(r"[A-Za-z0-9][A-Za-z0-9_-]{1,63}\Z")
DIGITS = str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789")
SCOPE = {"tehran", "تهران"}
UNIT = {"count": ("count", Decimal(1)), "g": ("kg", Decimal("0.001")),
        "kg": ("kg", Decimal(1)), "ml": ("l", Decimal("0.001")),
        "l": ("l", Decimal(1))}


def require_text(row, field, limit=512):
    val = row[field].strip()
    if not val or len(val) > limit or any(unicodedata.category(c) == "Cc" for c in val):
        raise ValueError("invalid_" + field)
    return val


def number(value, field, positive=True, integer=False):
    value = value.strip().translate(DIGITS)
    if len(value) > 24 or not NUM.fullmatch(value):
        raise ValueError("invalid_" + field)
    try:
        n = Decimal(value)
    except InvalidOperation:
        raise ValueError("invalid_" + field) from None
    if (n <= 0 if positive else n < 0) or n > Decimal("1000000000000"):
        raise ValueError("invalid_" + field)
    if integer and n != n.to_integral_value():
        raise ValueError("fractional_" + field)
    return n


def timestamp(value, now):
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})", value):
        raise ValueError("invalid_observed_at")
    try:
        dt = datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError:
        raise ValueError("invalid_observed_at") from None
    if dt.tzinfo is None or dt > now or now - dt > timedelta(days=7):
        raise ValueError("future_or_stale_observation")
    return dt.isoformat()


def validate_row(row, now):
    key = row["ingredient_key"].strip()
    if key not in PILOT:
        raise ValueError("ingredient_not_in_pilot")
    vid = require_text(row, "vendor_id", 48)
    pid = require_text(row, "product_id", 64)
    if not ID.fullmatch(vid) or not ID.fullmatch(pid):
        raise ValueError("invalid_product_or_vendor_id")
    if vid.lower() in {"all", "any", "marketplace", "global", "unknown", "none", "null", "default"}:
        raise ValueError("invalid_single_store")
    city = row["city"].strip().lower()
    if city not in SCOPE:
        raise ValueError("wrong_or_unknown_city")
    evidence = require_text(row, "evidence_ref")
    permission = require_text(row, "permission_ref")
    vendor = require_text(row, "vendor_name", 128)
    dt = timestamp(row["observed_at"].strip(), now)
    stock = number(row["stock_qty"], "stock_qty", positive=False, integer=True)
    if stock == 0:
        raise ValueError("out_of_stock")
    if row["retail_price_confirmed"].strip().lower() != "true":
        raise ValueError("regular_retail_price_not_confirmed")
    title = require_text(row, "title", 450)
    brand = require_text(row, "brand", 128)
    currency = row["currency"].strip().upper()
    if currency not in {"IRR", "IRT"}:
        raise ValueError("currency_must_be_IRR_or_IRT")
    qty = number(row["package_quantity"], "package_quantity")
    unit = row["package_unit"].strip().lower()
    if unit not in UNIT or UNIT[unit][0] != PILOT[key]:
        raise ValueError("incompatible_package_unit")
    if unit == "count" and qty != qty.to_integral_value():
        raise ValueError("fractional_package_count")
    qty *= UNIT[unit][1]
    if qty > 10000:
        raise ValueError("package_quantity_out_of_bounds")
    price = number(row["regular_price"], "regular_price", integer=True)
    selling = None
    if row["selling_price"].strip():
        selling = number(row["selling_price"], "selling_price", integer=True)
        if selling > price:
            raise ValueError("selling_price_exceeds_regular_price")
    factor = Decimal("0.1") if currency == "IRR" else Decimal(1)
    total = price * factor
    per_unit = total / qty
    if not Decimal(100) <= per_unit <= Decimal(500000000):
        raise ValueError("unit_price_out_of_bounds")
    return {
        "ingredient_key": key, "vendor_id": vid.lower(), "vendor_name": vendor,
        "city": "tehran", "product_id": pid, "title": title, "brand": brand,
        "observed_at": dt, "quantity_in_catalog_unit": str(qty),
        "catalog_unit": PILOT[key], "regular_price_raw": str(price),
        "currency_raw": currency, "selling_price_raw": str(selling) if selling is not None else None,
        "stock_qty": int(stock), "package_price_toman": str(total),
        "unit_price_toman": str(per_unit), "evidence_ref": evidence,
        "permission_ref": permission,
    }


def screen_bytes(raw, now=None):
    now = now or datetime.now(timezone.utc)
    if len(raw) > MAX_BYTES:
        raise ValueError("file_too_large")
    if now.tzinfo is None:
        raise ValueError("timezone_required")
    reader = csv.DictReader(io.StringIO(raw.decode("utf-8-sig"), newline=""), strict=True)
    if reader.fieldnames != list(FIELDS):
        raise ValueError("invalid_header_use_template")
    parsed, errors, identities, duplicates, stores = [], [], {}, set(), set()
    for index, row in enumerate(reader, start=2):
        if index > MAX_ROWS + 1:
            raise ValueError("too_many_rows")
        if None in row or any(v is None for v in row.values()):
            errors.append({"row": index, "reason": "column_count_mismatch"})
            continue
        # Reserve identity before checking availability or price. Invalid duplicates
        # must not allow a stale positive quote to survive.
        vid = row["vendor_id"].strip().lower()
        pid = row["product_id"].strip()
        ident = (vid, pid)
        if ID.fullmatch(vid) and ID.fullmatch(pid):
            if ident in identities:
                duplicates.add(ident)
                errors.append({"row": index, "reason": "duplicate_product_identity"})
            else:
                identities[ident] = index
        if vid:
            stores.add((vid, row["vendor_name"].strip()))
        try:
            sample = validate_row(row, now)
        except ValueError as exc:
            errors.append({"row": index, "reason": str(exc)})
            continue
        parsed.append((index, ident, sample))
    kept = []
    for index, ident, sample in parsed:
        if ident in duplicates:
            errors.append({"row": index, "reason": "conflicted_identity_held"})
        elif len(stores) != 1:
            errors.append({"row": index, "reason": "mixed_or_missing_store"})
        else:
            kept.append(sample)
    coverage = {key: sum(r["ingredient_key"] == key for r in kept) for key in PILOT}
    return {
        "status": "structural_pass_not_release_ready" if not errors and all(coverage.values())
                  else "held_incomplete_or_invalid",
        "independently_verified_ingredients": 0,
        "publication_allowed": False,
        "file_sha256": hashlib.sha256(raw).hexdigest(),
        "coverage": coverage, "samples_for_manual_crosscheck": kept, "errors": errors,
        "note": "Claims in CSV are not authenticated. Compare original seller evidence, permission, identity, variant and package against the existing adapter. Never treat this report as an import or release approval.",
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("csv_file", type=Path)
    args = parser.parse_args()
    try:
        with args.csv_file.open("rb") as stream:
            report = screen_bytes(stream.read(MAX_BYTES + 1))
    except (OSError, ValueError, UnicodeError, csv.Error) as exc:
        print(json.dumps({"status": "held_invalid_file", "publication_allowed": False,
                          "reason": str(exc)}, ensure_ascii=False))
        return 2
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if report["status"] == "structural_pass_not_release_ready" else 2


if __name__ == "__main__":
    raise SystemExit(main())

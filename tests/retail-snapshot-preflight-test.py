#!/usr/bin/env python3
import csv
from datetime import datetime, timezone
import importlib.util
import io
from pathlib import Path
import unittest
from decimal import Decimal

spec = importlib.util.spec_from_file_location("snapshot", Path(__file__).resolve().parents[1] / "tools/retail-snapshot-preflight.py")
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)
NOW = datetime(2026, 12, 30, 12, tzinfo=timezone.utc)

def row(**changes):
    out = dict(ingredient_key="egg", vendor_id="fixture_store", vendor_name="Synthetic store",
               city="tehran", product_id="sku12", title="تخم مرغ آزمایشی ۱۲ عددی",
               brand="Synthetic brand", package_quantity="12", package_unit="count",
               currency="IRT", regular_price="500000", selling_price="400000",
               stock_qty="5", observed_at="2026-12-30T11:00:00Z",
               retail_price_confirmed="true", evidence_ref="synthetic evidence",
               permission_ref="synthetic permission")
    out.update(changes)
    return out

def screen(*rows):
    out = io.StringIO(newline="")
    writer = csv.DictWriter(out, fieldnames=mod.FIELDS)
    writer.writeheader()
    writer.writerows(rows)
    return mod.screen_bytes(out.getvalue().encode(), NOW)

class Snapshot(unittest.TestCase):
    def test_regular_price_and_count(self):
        r=screen(row())
        s=r["samples_for_manual_crosscheck"][0]
        self.assertEqual(Decimal(s["unit_price_toman"]), Decimal(500000)/12)
        self.assertFalse(r["publication_allowed"])
        self.assertEqual(r["independently_verified_ingredients"],0)

    def test_rial_and_gram(self):
        r=screen(row(ingredient_key="butter", package_quantity="100", package_unit="g",
                     currency="IRR",regular_price="1500000",selling_price="1200000"))
        self.assertEqual(Decimal(r["samples_for_manual_crosscheck"][0]["unit_price_toman"]), Decimal(1500000))

    def test_millilitre_and_persian_digits(self):
        r=screen(row(ingredient_key="milk",package_quantity="۵۰۰",package_unit="ml",
                     regular_price="۷۵۰۰۰",selling_price=""))
        self.assertEqual(Decimal(r["samples_for_manual_crosscheck"][0]["unit_price_toman"]),Decimal(150000))

    def test_missing_evidence(self):
        for field in ["evidence_ref","permission_ref","brand","city","currency","stock_qty"]:
            with self.subTest(field=field):
                self.assertFalse(screen(row(**{field:""}))["samples_for_manual_crosscheck"])

    def test_bad_prices(self):
        for value in ["0","-1","NaN","Infinity","از 500000","500,000","100.1"]:
            with self.subTest(value=value):
                self.assertFalse(screen(row(regular_price=value))["samples_for_manual_crosscheck"])

    def test_no_sale_fallback(self):
        self.assertFalse(screen(row(regular_price="", selling_price="500000"))["samples_for_manual_crosscheck"])
        self.assertFalse(screen(row(retail_price_confirmed="false"))["samples_for_manual_crosscheck"])
        self.assertFalse(screen(row(selling_price="600000"))["samples_for_manual_crosscheck"])

    def test_stock_stale_and_wrong_city(self):
        for changes in [dict(stock_qty="0"),dict(city="shiraz"),dict(observed_at="2026-12-21T12:00:00Z"),
                        dict(observed_at="2026-12-31T12:00:00Z"), dict(observed_at="2026-12-30T11:00:00")]:
            with self.subTest(changes=changes):
                self.assertFalse(screen(row(**changes))["samples_for_manual_crosscheck"])

    def test_conflicting_duplicate_held_even_if_unavailable(self):
        self.assertFalse(screen(row(),row(stock_qty="0"))["samples_for_manual_crosscheck"])

    def test_mixed_store(self):
        self.assertFalse(screen(row(),row(vendor_id="other_store",product_id="sku2"))["samples_for_manual_crosscheck"])

    def test_incompatible_units(self):
        for changes in [dict(package_quantity="12.5"),dict(package_unit="kg"),dict(package_quantity="0")]:
            self.assertFalse(screen(row(**changes))["samples_for_manual_crosscheck"])

    def test_complete_structural_check_never_certifies(self):
        rows=[row(ingredient_key=k, product_id="sku"+str(i),package_unit=u,
                  package_quantity="1") for i,(k,u) in enumerate(mod.PILOT.items())]
        r=screen(*rows)
        self.assertEqual(r["status"],"structural_pass_not_release_ready")
        self.assertFalse(r["publication_allowed"])
        self.assertEqual(r["independently_verified_ingredients"],0)
        self.assertEqual(sum(r["coverage"].values()),12)

    def test_wrong_header_and_oversize(self):
        with self.assertRaises(ValueError):
            mod.screen_bytes(b"wrong,header\n",NOW)
        with self.assertRaises(ValueError):
            mod.screen_bytes(b"x"*(mod.MAX_BYTES+1),NOW)

if __name__ == "__main__":
    unittest.main(verbosity=2)

#!/usr/bin/env python3
"""Build .wordpress-org/blueprints/blueprint.json (WordPress.org Live Preview).

The demo store code lives in dev/playground/demo-data.php so it can be read and
linted as PHP; this script embeds it into a runPHP step.
"""
import json
import pathlib

root = pathlib.Path(__file__).resolve().parent.parent
code = (root / "dev/playground/demo-data.php").read_text(encoding="utf-8")

blueprint = {
    "$schema": "https://playground.wordpress.net/blueprint-schema.json",
    "meta": {
        "title": "Labhly Profit Ledger for WooCommerce demo",
        "description": "A small demo shop with product costs, 90 days of orders, refunds and expenses.",
        "author": "whyviru",
        "categories": ["WooCommerce"],
    },
    "landingPage": "/wp-admin/admin.php?page=labhly",
    "preferredVersions": {"php": "8.3", "wp": "latest"},
    "features": {"networking": True},
    "login": True,
    "steps": [
        {"step": "installPlugin", "pluginData": {"resource": "wordpress.org/plugins", "slug": "woocommerce"}, "options": {"activate": True}},
        {"step": "installPlugin", "pluginData": {"resource": "wordpress.org/plugins", "slug": "labhly-profit-ledger"}, "options": {"activate": True}},
        {"step": "runPHP", "code": code},
    ],
}

out = root / ".wordpress-org/blueprints/blueprint.json"
out.parent.mkdir(parents=True, exist_ok=True)
out.write_text(json.dumps(blueprint, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
print(f"Wrote {out.relative_to(root)} ({out.stat().st_size} bytes)")

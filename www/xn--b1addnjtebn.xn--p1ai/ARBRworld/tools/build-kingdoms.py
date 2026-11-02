#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Build the ARBR WORLD first-level administrative atlas.

Source: World Bank Global Administrative Divisions FeatureServer, WB_GAD_ADM1.
The script downloads only Russian Federation ADM1 polygons, validates the
response, and writes a compact GeoJSON FeatureCollection.

Requirements: Python 3.9+ (standard library only).
Run: python build-kingdoms.py
Optional: python build-kingdoms.py --output ../data/kingdoms.geojson

The generated data is licensed CC BY 4.0 by the World Bank dataset.
Keep the attribution in the map UI / data credits.
"""

from __future__ import annotations

import argparse
import json
import math
import sys
import time
import urllib.parse
import urllib.request
from pathlib import Path

SERVICE = (
    "https://services.arcgis.com/iQ1dY19aHwbSDYIF/ArcGIS/rest/services/"
    "World_Bank_Global_Administrative_Divisions/FeatureServer/2/query"
)
SOURCE_NAME = "World Bank Global Administrative Divisions — WB_GAD_ADM1"
SOURCE_DATE = "2026-08-28 (service data edit date)"
LICENSE = "CC BY 4.0"
USER_AGENT = "ARBR-WORLD-Atlas-Builder/1.0 (administrative boundary preprocessing)"


def request_geojson() -> dict:
    params = {
        "where": "ISO_A3='RUS'",
        "outFields": "FID,ISO_A3,ISO_A2,NAM_0,NAM_1,ADM1CD_c,WB_STATUS",
        "returnGeometry": "true",
        "outSR": "4326",
        "f": "geojson",
        "resultRecordCount": "2000",
        "maxAllowableOffset": "0.001",
        "geometryPrecision": "6",
    }
    url = SERVICE + "?" + urllib.parse.urlencode(params)
    req = urllib.request.Request(
        url,
        headers={"User-Agent": USER_AGENT, "Accept": "application/geo+json, application/json"},
    )
    with urllib.request.urlopen(req, timeout=180) as response:
        raw = response.read()
    try:
        data = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise RuntimeError("ArcGIS returned a response that is not valid UTF-8 GeoJSON.") from exc
    if not isinstance(data, dict) or not isinstance(data.get("features"), list):
        message = data.get("error", {}).get("message") if isinstance(data, dict) else None
        raise RuntimeError("GeoJSON features are missing. " + str(message or "Unknown service response."))
    return data


def ring_is_valid(ring: list) -> bool:
    if not isinstance(ring, list) or len(ring) < 4:
        return False
    for point in ring:
        if not isinstance(point, list) or len(point) < 2:
            return False
        lon, lat = point[0], point[1]
        if not isinstance(lon, (int, float)) or not isinstance(lat, (int, float)):
            return False
        if not math.isfinite(lon) or not math.isfinite(lat):
            return False
        if not (-180 <= lon <= 180 and -90 <= lat <= 90):
            return False
    return ring[0][:2] == ring[-1][:2]


def geometry_is_valid(geometry: dict) -> bool:
    if not isinstance(geometry, dict):
        return False
    kind = geometry.get("type")
    coords = geometry.get("coordinates")
    if kind == "Polygon":
        return isinstance(coords, list) and len(coords) > 0 and all(ring_is_valid(r) for r in coords)
    if kind == "MultiPolygon":
        return (
            isinstance(coords, list)
            and len(coords) > 0
            and all(isinstance(poly, list) and len(poly) > 0 and all(ring_is_valid(r) for r in poly)
                    for poly in coords)
        )
    return False


def clean_feature(feature: dict) -> dict:
    props = feature.get("properties") or {}
    geometry = feature.get("geometry")
    if not geometry_is_valid(geometry):
        raise ValueError(f"Invalid polygon geometry for feature {props.get('NAM_1')!r}")

    real_name = str(props.get("NAM_1") or "").strip()
    source_code = str(props.get("ADM1CD_c") or props.get("FID") or "").strip()
    if not real_name or not source_code:
        raise ValueError("A feature has no region name or stable source identifier.")

    # Fantasy names and exact administrative types will be curated in the next step.
    return {
        "type": "Feature",
        "id": source_code,
        "properties": {
            "sourceId": source_code,
            "sourceName": real_name,
            "sourceCountry": str(props.get("NAM_0") or "Russian Federation"),
            "sourceIso": str(props.get("ISO_A3") or "RUS"),
            "sourceStatus": str(props.get("WB_STATUS") or ""),
            "fantasyName": "",
            "holdingType": "",
            "capitalName": "",
            "atlasVersion": "2026-08-28",
        },
        "geometry": geometry,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Build ARBR WORLD regional polygons.")
    default_output = Path(__file__).resolve().parent.parent / "data" / "kingdoms.geojson"
    parser.add_argument("--output", type=Path, default=default_output)
    args = parser.parse_args()

    print("Downloading Russian Federation ADM1 boundaries…")
    data = request_geojson()
    features = [clean_feature(item) for item in data["features"]]

    if not 70 <= len(features) <= 120:
        raise RuntimeError(
            f"Unexpected feature count: {len(features)}. Expected 70–120. "
            "The source may have changed; inspect it before publishing."
        )

    ids = [item["properties"]["sourceId"] for item in features]
    names = [item["properties"]["sourceName"].casefold() for item in features]
    if len(ids) != len(set(ids)):
        raise RuntimeError("Duplicate source IDs found.")
    if len(names) != len(set(names)):
        raise RuntimeError("Duplicate region names found; manual review is required.")

    output = {
        "type": "FeatureCollection",
        "name": "ARBR WORLD — The Green Kingdom: first-level holdings",
        "metadata": {
            "source": SOURCE_NAME,
            "sourceService": SERVICE,
            "sourceDataEditDate": SOURCE_DATE,
            "license": LICENSE,
            "attribution": "World Bank Global Administrative Divisions (WB_GAD_ADM1), CC BY 4.0",
            "featureCount": len(features),
            "generatedAtUtc": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "note": (
                "Source polygons are administrative reference data. Fantasy names, "
                "holding classes and capitals are intentionally left blank for editorial review."
            ),
        },
        "features": sorted(features, key=lambda item: item["properties"]["sourceName"].casefold()),
    }

    args.output.parent.mkdir(parents=True, exist_ok=True)
    temp_path = args.output.with_suffix(args.output.suffix + ".tmp")
    temp_path.write_text(json.dumps(output, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")
    temp_path.replace(args.output)

    size_kb = args.output.stat().st_size / 1024
    print(f"Validated {len(features)} administrative polygons.")
    print(f"Saved: {args.output}")
    print(f"Size: {size_kb:,.1f} KB")
    print("Next: review the region list, assign fantasy names/types/capitals, then connect it to MapLibre.")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        raise SystemExit(1)

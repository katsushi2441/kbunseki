#!/usr/bin/env python3
"""通しの試験: ログイン → 試料を登録 → 見本のファイルを取り込む → データの画面・検索・報告書 → 画面の撮影。
使い方: tests/serve_local.sh 18345 を動かしてから  /usr/bin/python3 tests/e2e.py http://127.0.0.1:18345/kbunseki.php
撮影は outputs/shots/ に入る。JS のエラーと PHP の警告が出たら失敗にする。
"""
import pathlib
import re
import sys

from playwright.sync_api import sync_playwright

URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18345/kbunseki.php"
ROOT = pathlib.Path(__file__).resolve().parent.parent
S = ROOT / "samples_ref"
SHOTS = ROOT / "outputs" / "shots"
SHOTS.mkdir(parents=True, exist_ok=True)
FILES = [
    S / "shimadzu_gcms_ascii/toconnell_181022_banana_F3_split2.txt",
    S / "andi_netcdf/HP_MS.CDF",
    S / "jeol_sem_txt/probelab_Standard_BSE_100x_1024.txt",
    S / "jeol_sem_txt/probelab_Standard_BSE_100x_1024.jpg",
    S / "emsa_msa/probelab_Extracted_Spectrum.emsa",
    S / "shimadzu_labsolutions_ascii/fsecplotter2_mini_test1.txt",
    S / "andi_netcdf/VARIAN1.CDF",
]
errors = []


def check_page(page, what):
    body = page.content()
    for pat in ("Warning</b>", "Fatal error", "Notice</b>", "Deprecated</b>", "Uncaught"):
        if pat in body:
            errors.append(f"{what}: PHP {pat}")


with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP")
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))
    page.on("console", lambda m: m.type == "error" and errors.append(f"console: {m.text}"))
    page.goto(URL)
    if page.locator("input[name=pass]").count():
        page.fill("input[name=pass]", "localtest")
        page.click("button")
    page.goto(URL + "?p=new")
    page.fill("input[name=name]", "樹脂部品の異臭と付着物")
    page.fill("input[name=client]", "試験工業 品質保証課")
    page.fill("textarea[name=purpose]", "異臭の原因となる揮発成分の推定と、付着物の元素組成の確認。")
    page.click("button:has-text('保存')")
    page.wait_for_url(re.compile(r"p=sample"))
    sample_url = page.url
    page.set_input_files("#fi", [str(f) for f in FILES])
    page.click("button:has-text('取り込む')")
    page.wait_for_load_state()
    check_page(page, "取り込み")
    msg = page.locator(".ok-msg").all_inner_texts()
    err = page.locator(".err").all_inner_texts()
    print("取り込み:", msg, err)
    page.screenshot(path=str(SHOTS / "sample.png"), full_page=True)
    links = page.locator("a.ds").evaluate_all("els => els.map(e => [e.href, e.innerText.split('\\n')[0]])")
    print("データ:", len(links))
    for i, (href, label) in enumerate(links):
        page.goto(href)
        page.wait_for_timeout(300)
        check_page(page, label)
        if page.locator("tr.pk").count() > 2:
            page.locator("tr.pk").nth(2).click()
            page.wait_for_timeout(200)
        page.screenshot(path=str(SHOTS / f"data_{i}.png"), full_page=True)
        print(" ", i, label, "| peaks", page.locator("tr.pk").count())
    for q in ("Ethyl", "Si", "樹脂"):
        page.goto(URL + "?p=find&q=" + q)
        check_page(page, "find " + q)
        print("探す", q, ":", [h.inner_text() for h in page.locator("h2").all()])
    page.goto(URL + "?p=compounds")
    check_page(page, "compounds")
    page.screenshot(path=str(SHOTS / "compounds.png"), full_page=True)
    page.goto(sample_url.replace("p=sample", "p=report"))
    check_page(page, "report")
    page.screenshot(path=str(SHOTS / "report.png"), full_page=True)
    page.pdf(path=str(SHOTS / "report.pdf"), format="A4") if False else None
    # スマホの幅
    m = b.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2, is_mobile=True, storage_state=ctx.storage_state())
    mp = m.new_page()
    mp.on("pageerror", lambda e: errors.append(f"JS(mobile): {e}"))
    mp.goto(sample_url)
    mp.screenshot(path=str(SHOTS / "m_sample.png"), full_page=True)
    mp.goto(links[0][0])
    mp.wait_for_timeout(300)
    mp.screenshot(path=str(SHOTS / "m_data.png"), full_page=True)
    sw = mp.evaluate("document.documentElement.scrollWidth")
    if sw > 392:
        errors.append(f"スマホで横にはみ出す: {sw}px")
    b.close()

print("エラー:", errors or "なし")
sys.exit(1 if errors else 0)

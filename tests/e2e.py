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
    ROOT / "tests/fixtures/eds_quant_test.csv",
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
    # ===== 論文・研究のための機能 =====
    import io, json, hashlib, zipfile, xml.etree.ElementTree as ET
    ids = [int(re.search(r"id=(\d+)", h).group(1)) for h, _ in links]
    labels = dict(zip(ids, [l for _, l in links]))
    # 解析の記録 → 実験方法のひな形 → 保存 → 報告書に出る
    page.goto(sample_url)
    page.fill("#analyses input[name=software]", "GCMSsolution")
    page.fill("#analyses input[name=version]", "4.53")
    page.fill("#analyses textarea[name=settings]", "NIST17 で類似度検索。しきい値 1000。")
    page.click("#analyses button:has-text('記録を足す')")
    page.wait_for_load_state(); check_page(page, "解析の記録")
    if "GCMSsolution" not in page.locator("#analyses table").inner_text():
        errors.append("解析の記録が表に出ない")
    page.click("button:has-text('条件から書き出す')")
    page.wait_for_load_state(); check_page(page, "実験方法のひな形")
    tpl = page.locator("textarea[name=methods]").input_value()
    if "■" not in tpl or "GCMSsolution 4.53" not in tpl:
        errors.append("実験方法のひな形に条件か解析の記録が入らない: " + tpl[:200])
    page.click("button:has-text('実験方法を保存')")
    page.wait_for_load_state()
    page.goto(sample_url.replace("p=sample", "p=report"))
    if "実験方法" not in page.locator("h2").all_inner_texts():
        errors.append("報告書に実験方法が出ない")
    # 重ねて比べる（保持時間のデータを2本）
    rt_ids = []
    for i in ids:
        r = page.request.get(URL + f"?p=figcsv&ids={i}")
        if r.status == 200 and "保持時間" in r.text().split("\n")[0]:
            rt_ids.append(i)
    print("保持時間のデータ:", rt_ids)
    page.goto(URL + "?p=compare&ids=" + ",".join(map(str, rt_ids[:3])) + "&norm=1&stack=20")
    check_page(page, "compare")
    n_line = page.locator(".card svg polyline").count()
    if n_line != min(3, len(rt_ids)):
        errors.append(f"重ねた線の数が合わない: {n_line}")
    page.screenshot(path=str(SHOTS / "compare.png"), full_page=True)
    for size in ("single", "double"):
        r = page.request.get(URL + "?p=fig&ids=" + ",".join(map(str, rt_ids[:3])) + f"&size={size}&dl=1&lang=en&bw=1")
        if r.status != 200 or "svg" not in r.headers.get("content-type", ""):
            errors.append(f"fig {size}: {r.status}")
        else:
            root = ET.fromstring(r.body())
            if root.get("width") != ("85mm" if size == "single" else "170mm"):
                errors.append(f"fig {size} の幅: {root.get('width')}")
            if b"Retention time (min)" not in r.body():
                errors.append("英語の軸の名前が入らない")
    # 単位の違うデータ（TIC と HPLC）をそのまま重ねたら注意が出る・凡例の文字を書き替えられる
    page.goto(URL + "?p=compare&ids=" + ",".join(map(str, rt_ids)) + "&lab=" + "%E8%A9%A6%E6%96%99A%0A%E8%A9%A6%E6%96%99B")
    if not page.locator(".err:has-text('縦軸の単位')").count():
        errors.append("単位の違うデータの注意が出ない")
    if "試料A" not in page.locator(".card svg").first.inner_html() or "試料B" not in page.locator(".card svg").first.inner_html():
        errors.append("凡例の文字が書き替わらない")
    one = page.request.get(URL + f"?p=fig&ids={rt_ids[0]}&pk=10")
    ET.fromstring(one.body())
    # 横軸の違うデータは重ねない
    eds = [i for i in ids if "EDS" in labels[i] or "emsa" in labels[i].lower()]
    if eds:
        page.goto(URL + f"?p=compare&ids={rt_ids[0]},{eds[0]}")
        if not page.locator(".err").count():
            errors.append("横軸の違うデータを重ねても止まらない")
    csvr = page.request.get(URL + "?p=figcsv&ids=" + ",".join(map(str, rt_ids[:2])))
    if csvr.status != 200 or csvr.text().count("\n") < 50:
        errors.append("figcsv が少ない")
    # 量の表
    page.goto(URL + "?p=matrix&kind=gcms&val=area_pct")
    check_page(page, "matrix")
    page.screenshot(path=str(SHOTS / "matrix.png"), full_page=True)
    if "化合物" not in page.locator("h2").first.inner_text():
        errors.append("量の表の見出し")
    mc = page.request.get(URL + "?p=matrix&kind=gcms&val=area&csv=1")
    rows = mc.text().strip().split("\n")
    print("量の表 CSV:", len(rows), "行 /", rows[0][:80])
    if len(rows) < 3:
        errors.append("量の表の CSV が空")
    # 試料 × 元素の表（EDS の定量の結果）
    page.goto(URL + "?p=matrix&kind=eds&val=atom_pct")
    check_page(page, "matrix eds")
    if "試料 × 元素" not in page.locator("h1").inner_text():
        errors.append("元素の量の表の見出し")
    ec = page.request.get(URL + "?p=matrix&kind=eds&val=mass_pct&csv=1").text().strip().split("\n")
    print("元素の表 CSV:", len(ec), "行 /", ec[1:3])
    if len(ec) < 5 or not any(l.startswith("Fe,") and "17.55" in l for l in ec):
        errors.append("元素の表の CSV に Fe 17.55 が無い")
    # 補足資料の zip
    sid = re.search(r"id=(\d+)", sample_url).group(1)
    zr = page.request.get(URL + f"?p=pack&id={sid}")
    if zr.status != 200:
        errors.append(f"pack: {zr.status}")
    else:
        z = zipfile.ZipFile(io.BytesIO(zr.body()))
        bad = z.testzip()
        names = z.namelist()
        root = names[0].split("/")[0]
        sums = z.read(root + "/SHA256SUMS.txt").decode()
        for line in sums.strip().split("\n"):
            h_, n_ = line.split("  ", 1)
            if hashlib.sha256(z.read(root + "/" + n_)).hexdigest() != h_:
                errors.append("SHA-256 が合わない: " + n_)
        meta = json.loads(z.read(root + "/metadata.json"))
        print("補足資料:", len(names), "ファイル", "| 解析の記録", len(meta["analyses"]), "| 図", sum(1 for n in names if n.endswith(".svg")))
        if bad or "client" in json.dumps(meta) or "試験工業" in json.dumps(meta, ensure_ascii=False):
            errors.append("zip が壊れているか、依頼者が入っている")
        if not any(n.endswith("methods.txt") for n in names):
            errors.append("zip に methods.txt が無い")
    # AI の窓口（MCP）の量の表
    mr = page.request.post(URL + "?api=mcp", data=json.dumps({"cmd": "matrix", "args": {"kind": "gcms"}}), headers={"X-KBUNSEKI-Token": "testtoken123", "Content-Type": "application/json"})
    mj = mr.json()
    er = page.request.post(URL + "?api=mcp", data=json.dumps({"cmd": "matrix", "args": {"kind": "eds"}}), headers={"X-KBUNSEKI-Token": "testtoken123", "Content-Type": "application/json"}).json()
    if not er.get("ok") or not er["result"].get("elements"):
        errors.append("MCP matrix eds: " + str(er)[:200])
    if not mj.get("ok"):
        errors.append("MCP matrix: " + str(mj))
    sr = page.request.post(URL + "?api=mcp", data=json.dumps({"cmd": "sample", "args": {"id": int(sid)}}), headers={"X-KBUNSEKI-Token": "testtoken123", "Content-Type": "application/json"})
    if not sr.json()["result"].get("analyses"):
        errors.append("MCP sample に解析の記録が入らない")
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
    for pg in ("compare&ids=" + ",".join(map(str, rt_ids[:2])), "matrix", "sample&id=" + sid):
        mp.goto(URL + "?p=" + pg)
        mp.wait_for_timeout(200)
        sw = mp.evaluate("document.documentElement.scrollWidth")
        if sw > 392:
            errors.append(f"スマホで横にはみ出す（{pg}）: {sw}px")
        mp.screenshot(path=str(SHOTS / f"m_{pg.split('&')[0]}.png"), full_page=True)
    b.close()

print("エラー:", errors or "なし")
sys.exit(1 if errors else 0)

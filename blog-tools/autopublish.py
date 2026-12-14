#!/usr/bin/env python3
"""Soodpaz autonomous content producer. Fail closed: never commit partial articles."""
import base64, datetime as dt, json, os, pathlib, re, shutil, subprocess, sys, tempfile, urllib.request
from zoneinfo import ZoneInfo
ROOT = pathlib.Path(__file__).resolve().parents[1]
BLOG = ROOT / "theme/content/blog"
CAL = ROOT / "blog-plan/calendar.json"
KEY = os.environ.get("OPENAI_API_KEY", "")
def api(endpoint, data):
    req = urllib.request.Request("https://api.openai.com/v1/" + endpoint,
        data=json.dumps(data, ensure_ascii=False).encode(), headers={"Authorization":"Bearer "+KEY,"Content-Type":"application/json"})
    with urllib.request.urlopen(req, timeout=180) as resp:
        return json.load(resp)
def generate(slot):
    prompt = """Write an ORIGINAL Persian article for Soodpaz Iranian home food sellers.
Return ONLY a JSON object with keys html, meta, image_prompt. No markdown fences.
Topic: """ + json.dumps({k:slot.get(k) for k in ("working_title","focus_keyword","category","slug","publish_at")},ensure_ascii=False) + """
Requirements: 1000-1800 Persian words of HTML, no h1, >=3 h2, first paragraph includes focus keyword,
at least 3 links to #sp-link-calculator, #sp-link-hidden-costs, #sp-link-margin-vs-markup.
Include <div class="sp-ptable"><table> ... full breakdown and totals ... </table></div>.
Use ONLY explicitly marked hypothetical pricing scenarios; no purported current prices.
No fabricated statistics, testimonials or source URLs. Do not copy external content.
Tone conversational Persian, seller-focused; FAQ 3-5 items in meta.
meta keys: slug,category,title,seo_title,focus_keyword,meta_description,publish_at,cta,faq,sources,image,tags,excerpt,summary.
Use empty sources [] when no external research. All prices clearly marked سناریوی فرضی.
No manually inserted CTAs; site theme inserts them.
seo_title <=60 chars, meta_description 120-160 chars. image_prompt in English:
photorealistic 16:9 food editorial still life related to the topic, no text, logo, or people.
"""
    response=api("chat/completions",{"model":os.environ.get("SOODPAZ_TEXT_MODEL","gpt-4.1"),
        "temperature":0.5,"response_format":{"type":"json_object"},
        "messages":[{"role":"system","content":"You are a careful Iranian Persian food-business editor. Output valid JSON only."},{"role":"user","content":prompt}]})
    result=json.loads(response["choices"][0]["message"]["content"])
    meta=result["meta"]
    for k in ("slug","category","publish_at","focus_keyword"):
        meta[k]=slot[k]
    meta["cta"]="food" if slot["category"] in ("home-food","catering") else "calculator"
    meta.setdefault("sources",[])
    return result["html"],meta,result["image_prompt"]
def picture(prompt, dest):
    result=api("images/generations",{"model":os.environ.get("SOODPAZ_IMAGE_MODEL","gpt-image-1"),
        "prompt":prompt + ". Photorealistic editorial food photography, 16:9 wide crop, no words, no logo, no faces.",
        "size":"1536x1024","n":1})
    item=result["data"][0]
    if "b64_json" not in item:
        raise ValueError("Image API returned no image bytes")
    dest.write_bytes(base64.b64decode(item["b64_json"]))
def validate(folder, meta, html):
    sys.path.insert(0,str(ROOT/"blog-tools"))
    import build_index
    errors, warnings, wc=build_index.check(meta["category"]+"/"+meta["slug"],meta,html)
    if errors or not 1000 <= wc <= 1800 or not meta.get("faq") or '<div class="sp-ptable">' not in html:
        raise ValueError("Article quality gate: "+str((errors,warnings,wc)))
    expected=[meta["slug"]+".webp"]+[meta["slug"]+"-"+str(w)+".webp" for w in (960,640,400)]
    if not all((folder/n).is_file() for n in expected):
        raise ValueError("Missing WebP sizes")
def main():
    if not KEY:
        raise RuntimeError("OPENAI_API_KEY repository secret is required; no content was published.")
    calendar=json.loads(CAL.read_text(encoding="utf-8"))
    now=dt.datetime.now(ZoneInfo("Asia/Tehran"))
    candidates=[x for x in calendar["posts"] if x.get("status")=="planned"
       and dt.datetime.fromisoformat(x["publish_at"])>now+dt.timedelta(hours=3)]
    candidates.sort(key=lambda x:x["publish_at"])
    selected=candidates[:2]
    if not selected:
        print("No future planned slots; nothing to generate");return
    completed=[]
    for slot in selected:
        folder=BLOG/slot["category"]/slot["slug"]
        if folder.exists():
            print("Existing folder, skip without overwriting:",folder);continue
        try:
            html,meta,image_prompt=generate(slot)
            with tempfile.TemporaryDirectory() as tmp:
                stage=pathlib.Path(tmp)/slot["slug"]
                stage.mkdir()
                (stage/"post.html").write_text(html,encoding="utf-8")
                (stage/"meta.json").write_text(json.dumps(meta,ensure_ascii=False,indent=2),encoding="utf-8")
                source=pathlib.Path(tmp)/"source.png"
                queue=ROOT/"blog-plan/image-queue"/(slot["slug"]+".jpg")
                if queue.is_file(): source=queue
                else: picture(image_prompt,source)
                subprocess.run([sys.executable,str(ROOT/"blog-tools/image.py"),str(source),str(stage)],check=True)
                meta=json.loads((stage/"meta.json").read_text(encoding="utf-8"))
                folder.parent.mkdir(parents=True,exist_ok=True)
                shutil.move(str(stage),str(folder))
                try:
                    validate(folder,meta,html)
                except Exception:
                    shutil.rmtree(folder)
                    raise
            slot["status"]="published"
            completed.append(slot["slug"])
        except Exception as exc:
            print("SKIPPED",slot["slug"],repr(exc),file=sys.stderr)
    if not completed:
        raise RuntimeError("No complete articles produced; no files committed.")
    CAL.write_text(json.dumps(calendar,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    subprocess.run([sys.executable,str(ROOT/"blog-tools/build_index.py")],check=True)
    day=now.strftime("%Y-%m-%d")
    log=ROOT/"blog-plan/log"/(day+"-pipeline.md")
    log.write_text("# اجرای مستقل "+day+"\n\nمقالات کامل آماده و کنترل‌شده: "+", ".join(completed)+"\n",encoding="utf-8")
    print("READY:",completed)
if __name__=="__main__":
    main()

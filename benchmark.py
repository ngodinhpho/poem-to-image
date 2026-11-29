"""
benchmark.py — Sinh ảnh cho một BỘ THƠ CỐ ĐỊNH với seed cố định, để so sánh các cấu hình/phiên bản một cách công bằng.

Quy trình so sánh "trước/sau cải tiến" (ví dụ đổi SD_STEPS, SD_GUIDANCE, style, bật/tắt sửa mặt...):
  1. Sửa cấu hình trong .env (hoặc code) → chạy:   python benchmark.py --label moi --out bench_moi
  2. Đổi lại cấu hình cũ                → chạy:   python benchmark.py --label cu  --out bench_cu
  3. Chấm điểm từng thư mục:               python clip_eval.py folder --manifest bench_moi/manifest.csv --out moi.csv
                                           python clip_eval.py folder --manifest bench_cu/manifest.csv  --out cu.csv
  → so sánh "trung bình clip_poem" của hai nhãn (và xem ảnh bằng mắt, nhờ người khác chấm mù nếu có thể).

Muốn chỉ thay đổi phần Stable Diffusion mà GIỮ NGUYÊN cách Gemini hiểu thơ (Gemini không hoàn toàn lặp lại được),
dùng chung một file cache:  --cache analysis_cache.json   (lần đầu ghi, các lần sau đọc).

Muốn so với hệ thống CŨ (đã bỏ khỏi code này): chạy hệ thống cũ trên cùng các bài trong benchmark_poems.json,
lưu ảnh vào một thư mục + viết manifest.csv (cột poem,file,label) rồi chấm bằng clip_eval.py như trên.

Lưu ý: tắt ai_server.py đang chạy trước khi benchmark (hai tiến trình cùng nạp model sẽ tranh VRAM).
"""
import argparse
import csv
import json
import sys
import time
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent


def main(argv=None):
    ap = argparse.ArgumentParser(description="Sinh ảnh cho bộ thơ benchmark")
    ap.add_argument("--label", required=True, help="tên cấu hình, ví dụ: moi, cu, steps20")
    ap.add_argument("--out", required=True, help="thư mục lưu ảnh + manifest.csv")
    ap.add_argument("--poems", default=str(BASE_DIR / "benchmark_poems.json"))
    ap.add_argument("--seed-base", type=int, default=1000, help="bài thứ i dùng seed = seed-base + i")
    ap.add_argument("--cache", default=None, help="file JSON lưu cách Gemini hiểu từng bài (để giữ cố định giữa các lần chạy)")
    ap.add_argument("--limit", type=int, default=None, help="chỉ chạy N bài đầu (để thử nhanh)")
    args = ap.parse_args(argv)

    poems = json.loads(Path(args.poems).read_text(encoding="utf-8"))
    if args.limit:
        poems = poems[:args.limit]
    out_dir = Path(args.out)
    out_dir.mkdir(parents=True, exist_ok=True)
    cache_path = Path(args.cache) if args.cache else None
    cache = json.loads(cache_path.read_text(encoding="utf-8")) if cache_path and cache_path.exists() else {}

    import ai_server as ai          # nạp model Stable Diffusion (mất một lúc)

    rows = []
    for i, poem in enumerate(poems):
        t = time.time()
        try:
            res = ai.generate_image(poem, seed=args.seed_base + i, info=cache.get(poem))
        except ai.JobError as e:
            print(f"[{i + 1}/{len(poems)}] LỖI: {e}")
            continue
        cache[poem] = res["info"]
        name = f"{i + 1:03d}.png"
        res["image"].save(out_dir / name, format="PNG")
        rows.append({"label": args.label, "file": name, "poem": poem, "seed": res["seed"], "genre": res["info"]["genre"],
                     "seconds": res["seconds"], "prompt": res["positive"]})
        print(f"[{i + 1}/{len(poems)}] {name}  {time.time() - t:.0f}s  {poem.splitlines()[0]}")
        if cache_path:
            cache_path.write_text(json.dumps(cache, ensure_ascii=False, indent=1), encoding="utf-8")

    with open(out_dir / "manifest.csv", "w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=["label", "file", "poem", "seed", "genre", "seconds", "prompt"])
        w.writeheader()
        w.writerows(rows)
    print(f"\nXong {len(rows)}/{len(poems)} ảnh. Manifest: {out_dir / 'manifest.csv'}")
    print(f"Bước tiếp: python clip_eval.py folder --manifest {out_dir / 'manifest.csv'}")


if __name__ == "__main__":
    sys.exit(main())

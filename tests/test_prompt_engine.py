"""Test phần logic không cần GPU/mạng. Chạy:  python -m unittest discover -s tests -v"""
import json
import os
import sys
import unittest
from types import SimpleNamespace

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import prompt_engine as pe  # noqa: E402


def gemini_json(**kw):
    base = {"interpretation": "x", "genre": "ca_dao", "setting": "a calm lotus pond at dawn",
            "subjects": [], "characters": [], "time_and_weather": "early morning mist",
            "mood_colors": "soft green and pink", "avoid": []}
    base.update(kw)
    return base


class NormalizeTests(unittest.TestCase):
    def test_valid(self):
        info = pe.normalize(gemini_json(subjects=["a single white egret"]))
        self.assertEqual(info["genre"], "ca_dao")
        self.assertEqual(info["subjects"], ["a single white egret"])

    def test_vietnamese_leak_is_dropped(self):
        info = pe.normalize(gemini_json(subjects=["con cò trắng", "a single white egret"]))
        self.assertEqual(info["subjects"], ["a single white egret"])

    def test_bad_enums_fall_back(self):
        info = pe.normalize(gemini_json(genre="???", characters=[
            {"gender": "alien", "age": "ancient", "description": "one Vietnamese farmer"}]))
        self.assertEqual(info["genre"], pe.DEFAULT_GENRE)
        self.assertEqual(info["characters"][0]["gender"], "unspecified")
        self.assertEqual(info["characters"][0]["age"], "adult")

    def test_empty_result_rejected(self):
        self.assertIsNone(pe.normalize(gemini_json(setting="", subjects=[], characters=[])))
        self.assertIsNone(pe.normalize("not a dict"))

    def test_clean_json_handles_code_fence_and_noise(self):
        raw = "```json\n" + json.dumps(gemini_json()) + "\n```\nthanks"
        self.assertEqual(pe._clean_json(raw)["genre"], "ca_dao")


class BuildPromptTests(unittest.TestCase):
    def test_metaphor_poem_has_no_people_and_no_gender_negative(self):
        # "Công cha như núi Thái Sơn": Gemini chỉ trả ngọn núi → không có nhân vật
        info = pe.normalize(gemini_json(setting="a towering mountain peak", characters=[]))
        pos, neg, _ = pe.build_prompts(info)
        self.assertNotIn("woman", neg)
        self.assertNotIn("deformed face", neg)
        self.assertIn("towering mountain", pos)

    def test_single_gender_negative_survives(self):
        info = pe.normalize(gemini_json(characters=[
            {"gender": "male", "age": "young", "description": "one young Vietnamese man in ao ba ba"}]))
        _, neg, _ = pe.build_prompts(info)
        self.assertIn("woman", neg)       # bản cũ: thêm ở cuối nên bị CLIP cắt mất

    def test_both_genders_no_gender_negative(self):
        info = pe.normalize(gemini_json(characters=[
            {"gender": "male", "age": "young", "description": "one Vietnamese man"},
            {"gender": "female", "age": "young", "description": "one Vietnamese woman"}]))
        _, neg, _ = pe.build_prompts(info)
        self.assertNotIn("girl, female", neg)
        self.assertNotIn("man, boy, male", neg)

    def test_token_budget_never_exceeded(self):
        long = " ".join(["verdant"] * 20)
        info = pe.normalize(gemini_json(
            setting=long, subjects=[long, long, long, long],
            characters=[{"gender": "female", "age": "elder", "description": long}] * 3,
            time_and_weather=long, mood_colors=long, avoid=["gun", "mandarin", "tank", "sword", "ship"]))
        pos, neg, meta = pe.build_prompts(info)
        self.assertLessEqual(pe.estimate_tokens(pos), pe.CLIP_MAX_TOKENS)
        self.assertLessEqual(pe.estimate_tokens(neg), pe.CLIP_MAX_TOKENS)

    def test_style_always_kept_and_scene_first(self):
        info = pe.normalize(gemini_json(setting=" ".join(["wide"] * 20), subjects=["x " * 9] * 4))
        pos, _, _ = pe.build_prompts(info)
        self.assertTrue(pos.startswith(pe.QUALITY_PREFIX))
        self.assertTrue(pos.endswith(pe.STYLES["ca_dao"][0]))

    def test_style_has_no_scene_content(self):
        for genre, (pos, _neg) in pe.STYLES.items():
            for banned in ("mountain", "countryside", "golden hour", "moonlit", "village"):
                self.assertNotIn(banned, pos, genre)

    def test_avoid_terms_go_to_negative_first(self):
        info = pe.normalize(gemini_json(avoid=["gun"]))
        _, neg, _ = pe.build_prompts(info)
        self.assertTrue(neg.startswith("gun"))


class _FakeErr(Exception):
    pass


class RotatorTests(unittest.TestCase):
    def test_rotates_on_quota_then_succeeds(self):
        try:
            import google.genai  # noqa: F401
        except ImportError:
            self.skipTest("chưa cài google-genai")
        rot = pe.GeminiRotator(["key-A", "key-B"])
        calls = []

        class FakeClient:
            def __init__(self, api_key):
                self.api_key = api_key
                self.models = SimpleNamespace(generate_content=self._gen)

            def _gen(self, model, contents, config):
                calls.append(self.api_key)
                if self.api_key == "key-A":
                    raise _FakeErr("429 RESOURCE_EXHAUSTED")
                return SimpleNamespace(text="ok")

        rot._genai = SimpleNamespace(Client=FakeClient)
        rot.client = FakeClient("key-A")
        self.assertEqual(rot.generate("m", "p", None).text, "ok")
        self.assertEqual(calls, ["key-A", "key-B"])      # key-A bị bỏ ngay, không dò lại 2 lần

    def test_model_not_found_returns_none_without_rotating(self):
        try:
            import google.genai  # noqa: F401
        except ImportError:
            self.skipTest("chưa cài google-genai")
        rot = pe.GeminiRotator(["key-A", "key-B"])

        class FakeClient:
            models = SimpleNamespace(generate_content=lambda **k: (_ for _ in ()).throw(_FakeErr("404 NOT_FOUND")))

        rot.client = FakeClient()
        self.assertIsNone(rot.generate("gone-model", "p", None))
        self.assertEqual(rot.idx, 0)


class AnalyzePoemTests(unittest.TestCase):
    def test_retries_next_model_when_first_returns_garbage(self):
        try:
            import google.genai  # noqa: F401
        except ImportError:
            self.skipTest("chưa cài google-genai")
        seq = iter([SimpleNamespace(text="not json at all"), SimpleNamespace(text="still not json"),
                    SimpleNamespace(text=json.dumps(gemini_json(moderation={"verdict": "allow", "category": "none"})))])
        fake = SimpleNamespace(generate=lambda model, contents, config: next(seq))
        old = pe.GEMINI_MODELS
        pe.GEMINI_MODELS = ["m1", "m2"]
        try:
            info = pe.analyze_poem("thơ", fake)
        finally:
            pe.GEMINI_MODELS = old
        self.assertEqual(info["genre"], "ca_dao")


if __name__ == "__main__":
    unittest.main()

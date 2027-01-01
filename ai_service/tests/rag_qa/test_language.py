"""The answer language follows the question."""
import pytest

from modules.rag_qa.generation import NOT_FOUND, NOT_FOUND_EN, answer_extractive, build_messages, detect_language


@pytest.mark.parametrize("question, lang", [
    ("Khóa ngoại là gì?", "vi"),
    ("soft margin svm dung de lam gi", "vi"),
    ("list va tuple khac nhau the nao", "vi"),
    ("So sánh INNER JOIN và LEFT JOIN", "vi"),
    ("What is a hash table?", "en"),
    ("Explain the difference between a list and a tuple", "en"),
    ("limitations of PCA", "en"),
    ("Khóa ngoại là gì? Trả lời bằng tiếng Anh", "en"),
    ("What is a foreign key? Answer in Vietnamese", "vi"),
    ("Hello", "en"),
    ("xin chao", "vi"),
    ("PCA", "vi"),
])
def test_detect_language(question, lang):
    assert detect_language(question) == lang


def test_messages_and_not_found_use_the_question_language():
    assert answer_extractive("What is quantum computing?", []) == NOT_FOUND_EN
    assert answer_extractive("Lượng tử là gì?", []) == NOT_FOUND
    assert "Answer in English" in build_messages("What is PCA?", [], [], "en")[-1]["content"]
    assert "tiếng Việt" in build_messages("PCA là gì?", [], [], "vi")[-1]["content"]

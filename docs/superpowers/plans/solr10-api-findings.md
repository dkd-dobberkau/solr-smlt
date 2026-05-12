# Solr 10 / Lucene 10 API Findings — captured during Task 1

**Solr version inspected:** 10.0.0
**Lucene version inspected:** 10.0.0

---

## MoreLikeThis

- **Location:** `org.apache.lucene.queries.mlt.MoreLikeThis` — **UNCHANGED**. The class remains in the same package in `lucene-queries-10.0.0.jar`.
- **Constructor signature:** `MoreLikeThis(IndexReader)` and `MoreLikeThis(IndexReader, TFIDFSimilarity)` — identical to Solr 9.
- **Key methods used by SMLT — all still present, names unchanged:**
  - `setMinTermFreq(int)` ✓
  - `setMinDocFreq(int)` ✓
  - `setFieldNames(String[])` ✓
  - `setAnalyzer(Analyzer)` ✓
  - `like(int) throws IOException` ✓

No changes required for the MLT path.

---

## FloatVectorValues iteration

The API changed significantly in Lucene 10. `FloatVectorValues` extends `KnnVectorValues`, and the iteration model is now iterator-based via `KnnVectorValues.DocIndexIterator`.

### Old pattern (Solr 9 / Lucene 9):
```java
FloatVectorValues vectorValues = ctx.reader().getFloatVectorValues(vectorField);
int ord = vectorValues.advance(localDocId);   // advance directly on FloatVectorValues
if (ord == localDocId) {
    float[] vec = vectorValues.vectorValue();  // no-arg vectorValue()
}
```

### New pattern (Solr 10 / Lucene 10):

`FloatVectorValues` no longer inherits `advance()` from `DocIdSetIterator` directly. The correct approach is to use the `iterator()` method from `KnnVectorValues`, which returns a `KnnVectorValues.DocIndexIterator` (a `DocIdSetIterator` subclass with an extra `index()` method returning the current ordinal).

`vectorValue(int ord)` now takes an explicit **ordinal** argument (the value returned by `iterator.index()`), not a doc ID.

```java
FloatVectorValues vectorValues = ctx.reader().getFloatVectorValues(vectorField);
if (vectorValues == null) continue;

KnnVectorValues.DocIndexIterator iter = vectorValues.iterator();
// advance() inherited from DocIdSetIterator — advances by doc ID
int docId = iter.advance(localDocId);
if (docId == localDocId) {
    int ord = iter.index();                    // ordinal for vectorValue()
    float[] vec = vectorValues.vectorValue(ord).clone();
}
```

- `iterator()` returns: `KnnVectorValues.DocIndexIterator` (extends `DocIdSetIterator`)
- Advancing to a docId: `iter.advance(localDocId)` — same semantics as before, returns reached docId
- Reading vector at ordinal: `vectorValues.vectorValue(iter.index())` — takes int ordinal, not int docId

---

## TotalHits

`TotalHits` is now a **Java Record** in Lucene 10.

- `totalHits.value` (the public field) no longer exists.
- **Replacement:** `totalHits.value()` — a generated record accessor **method**.

### Old code (Solr 9):
```java
if (topDocs.totalHits.value == 0) { ... }
```

### New code (Solr 10):
```java
if (topDocs.totalHits.value() == 0) { ... }
```

`relation()` accessor method replaces the `relation` field identically.

---

## TopDocs

- Shape is **unchanged** — `totalHits` is still a public field of type `TotalHits`, and `scoreDocs` is still `ScoreDoc[]`.
- The only breaking change is inside `TotalHits` itself (field → method accessor, as above).

---

## Conclusion for Task 6

**Use Task 6 path A (moved MLT, simple port).**

`MoreLikeThis` is still present in `lucene-queries` at the same package path with the same API. No inline implementation is required.

The two concrete changes Task 6 must make to `SemanticMoreLikeThisComponent.java`:

1. **`readVector()`** — replace `vectorValues.advance(localDocId)` + `vectorValues.vectorValue()` with the iterator pattern:
   ```java
   KnnVectorValues.DocIndexIterator iter = vectorValues.iterator();
   int reached = iter.advance(localDocId);
   if (reached == localDocId) {
       return vectorValues.vectorValue(iter.index()).clone();
   }
   ```

2. **`findSourceDoc()`** — replace `topDocs.totalHits.value` with `topDocs.totalHits.value()`:
   ```java
   if (topDocs.totalHits.value() == 0) { return -1; }
   ```

No other API surfaces used by SMLT changed between Lucene 9 and Lucene 10.

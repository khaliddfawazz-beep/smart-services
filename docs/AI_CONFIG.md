# AI Configuration Log

## التاريخ: 2026-12-11

### Triage Workflow (`request-triage`)
- النموذج: Gemini 3.5 Flash-Lite
- Thinking: minimal
- Temperature: (مخفي من Dify - افتراضي)
- Max Tokens: اقصلى حد 

### Answer Workflow (`rag-answer`)
- النموذج: Gemini 3.5 Flash-Lite
- Thinking: low (أو minimal بعد التعديل الأخير)
- Temperature: (مخفي من Dify - افتراضي)
- Max Tokens:اقصلى حد 
- JSON Mode: (مفعل/معطل)

### Embedding
- gemini-embedding-001

### Dify
- Cloud (Sandbox - Free)
- حدود: 200 رسالة، 50 وثيقة، 5000 استدعاء API شهرياً

### Timeouts & Thresholds
- AI_RAG_MIN_SCORE: 0.60
- retrieve: 8s
- triage: 15s
- answer: 25s
- max_total: 30s
- min_seconds_for_rag: 8s

### الأداء (آخر قياس)
- WiFi (answered): ~7s
- Danger (safety_blocked): ~3s
- OutOfScope (unavailable): ~3s
- Manual (answered بعد التعديلات): ~5s
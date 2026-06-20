import os, json
from fastapi import FastAPI, Request
from fastapi.responses import HTMLResponse, FileResponse
from fastapi.staticfiles import StaticFiles
from fastapi.middleware.cors import CORSMiddleware
from openai import OpenAI

app = FastAPI()

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)

# Pluggable AI provider architecture — currently OpenAI, extensible to Gemini, Claude, etc.
AI_PROVIDERS = {
    "openai": {
        "name": "OpenAI",
        "models": ["gpt-5.5", "gpt-5.5-pro", "gpt-4.1", "o3"],
        "default_model": "gpt-5.5"
    }
    # Future: "google": {...}, "anthropic": {...}, "microsoft": {...}
}

ATS_SYSTEM_PROMPT = """You are a professional CV/resume writing assistant with deep expertise in Applicant Tracking Systems (ATS).

CRITICAL ATS RULES you must follow in ALL generated content:
1. Use standard, ATS-recognized section headings (Work Experience, Education, Skills, Certifications)
2. Include industry-standard keywords and phrases that ATS scanners look for
3. Use strong, measurable action verbs: Led, Developed, Implemented, Increased, Managed, Designed, Optimized, Delivered, Achieved, Streamlined
4. Quantify achievements with numbers, percentages, and metrics wherever possible
5. Avoid special characters, tables, graphics, or complex formatting
6. Use standard job titles that match common ATS keyword databases
7. Include both spelled-out terms and acronyms (e.g., "Search Engine Optimization (SEO)")
8. Keep language professional, clear, and jargon-appropriate for the industry
9. Prioritize hard skills and technical competencies that ATS systems scan for
10. Use reverse chronological format for dates

Return ONLY what is asked — no explanations, labels, quotes, or extra formatting."""

def get_client(provider="openai"):
    if provider == "openai":
        key = os.environ.get("OPENAI_API_KEY", "")
        return OpenAI(api_key=key) if key else None
    return None

def build_prompt(field_type, hint, context):
    dob = context.get("dob", "")
    name = context.get("name", "the applicant")
    title = context.get("title", "professional")
    country = context.get("country", "Canada")
    company = context.get("company", "a company")
    target_role = context.get("target_role", "")
    industry = context.get("industry", "")

    ats_suffix = ""
    if target_role or industry:
        ats_suffix = f" Optimize for ATS by including keywords relevant to {target_role or industry} roles."

    prompts = {
        "address": f"Generate a realistic residential address in {hint or country}. Return ONLY the address with house number, street, city, province/state, postal code.",
        "phone": f"Generate a realistic phone number for {hint or country}. Return ONLY the phone number in standard international format.",
        "professional_title": f"Suggest a professional title/headline for someone who is {hint or 'a professional'}. Make it ATS-friendly with industry-standard terminology. Return ONLY the title, 2-6 words.{ats_suffix}",
        "summary": f"Write an ATS-optimized professional CV summary (3-4 sentences) for {name}, a {title}. Context: {hint}. Include industry keywords, measurable achievements, and core competencies that ATS systems scan for.{ats_suffix} Return ONLY the summary paragraph.",
        "certificate_name": f"Suggest a real, well-known professional certificate/certification related to: {hint}. Choose one that ATS systems commonly recognize. Return ONLY the full certificate name.",
        "certificate_issuer": f"What organization issues the certification: {hint}? Return ONLY the organization name.",
        "certificate_date": f"Suggest a realistic month and year (e.g. 'March 2020') for when someone born {dob} would earn: {hint}. Return ONLY the date.",
        "job_title": f"Suggest a standard, ATS-friendly job title related to: {hint}. Use industry-standard terminology that ATS systems recognize.{ats_suffix} Return ONLY the job title.",
        "company_name": f"Suggest a realistic company/organization name for a {hint} role in {country}. Return ONLY the company name.",
        "job_dates": f"Suggest realistic employment start and end dates (e.g. 'Jan 2018 - Dec 2021' or 'Mar 2020 - Present') for someone born {dob} working as {hint}. Return ONLY the date range.",
        "job_bullets": f"Write 3-4 ATS-optimized achievement bullet points for a {hint} at {company}. Use strong action verbs (Led, Developed, Implemented, Increased, etc.), quantify results with numbers/percentages, include industry keywords.{ats_suffix} Return each bullet on its own line starting with '- '.",
        "degree_name": f"Suggest a degree/qualification related to: {hint}. Use the standard full degree name that ATS recognizes. Return ONLY the degree name (e.g. 'Bachelor of Science in Mathematics').",
        "institution_name": f"Suggest a well-known educational institution for studying {hint} in {country}. Return ONLY the institution name.",
        "education_dates": f"Suggest realistic education dates (e.g. 'Sep 2000 - Jun 2004') for someone born {dob} studying {hint}. Return ONLY the date range.",
        "skills": f"List 6-8 ATS-optimized professional skills for someone working in {hint}. Include both technical/hard skills and industry-standard tool names that ATS systems scan for.{ats_suffix} Return as a comma-separated list.",
        "language_level": f"What is a common proficiency level for {hint}? Return ONLY one of: Native, Fluent, Advanced, Intermediate, Basic.",
        "project_name": f"Suggest a professional project name related to: {hint}. Return ONLY the project name.",
        "project_description": f"Write a brief 1-2 sentence ATS-friendly project description for: {hint}. Include technologies and measurable impact.{ats_suffix} Return ONLY the description.",
        "project_tech": f"List the key technologies/tools for a project about: {hint}. Include standard names that ATS systems recognize. Return as a comma-separated list.",
        "interests": f"Suggest 4-6 professional interests for someone who works as {hint}. Return as a comma-separated list.",
        "ats_keywords": f"For a {hint} role, list the top 10 ATS keywords that recruiters and ATS systems scan for. Return as a comma-separated list.",
        "ats_score_tips": f"Given this CV data: {hint}, suggest 3 specific improvements to boost ATS compatibility. Return each tip on its own line starting with '- '.",
        "generic": f"For a professional CV, generate ATS-optimized content based on: {hint}. Include industry keywords and measurable achievements.{ats_suffix} Return ONLY the requested content.",
    }
    return prompts.get(field_type, prompts["generic"])

@app.post("/api/generate")
async def generate(request: Request):
    body = await request.json()
    field_type = body.get("field_type", "generic")
    hint = body.get("hint", "")
    context = body.get("context", {})
    provider = body.get("provider", "openai")
    model = body.get("model", AI_PROVIDERS.get(provider, {}).get("default_model", "gpt-5.5"))

    client = get_client(provider)
    if not client:
        return {"error": "No API key configured for " + provider, "text": ""}

    prompt = build_prompt(field_type, hint, context)

    try:
        resp = client.chat.completions.create(
            model=model,
            messages=[
                {"role": "system", "content": ATS_SYSTEM_PROMPT},
                {"role": "user", "content": prompt}
            ],
            max_completion_tokens=500
        )
        text = resp.choices[0].message.content.strip()
        return {"text": text, "model": model, "provider": provider}
    except Exception as e:
        return {"error": str(e), "text": ""}

CORRECTION_SYSTEM_PROMPT = """You are a professional text corrector for CV/resume content. 
Fix ALL of the following in the user's text:
- Capitalization (proper nouns, sentence starts, titles)
- Spelling mistakes
- Grammar errors
- Punctuation
- Professional tone and phrasing

RULES:
- Keep the SAME meaning and intent — do NOT add or remove information
- Do NOT add explanations, quotes, or labels
- If the text is a name, capitalize it properly (e.g. "john smith" → "John Smith")
- If the text is an address, format it properly
- If the text is a list of skills, capitalize each properly
- Return ONLY the corrected text, nothing else
- If the text is already perfect, return it unchanged"""

@app.post("/api/correct")
async def correct(request: Request):
    body = await request.json()
    text = body.get("text", "")
    field_type = body.get("field_type", "general")
    provider = body.get("provider", "openai")
    model = body.get("model", AI_PROVIDERS.get(provider, {}).get("default_model", "gpt-5.5"))

    if not text.strip():
        return {"text": text, "changed": False}

    client = get_client(provider)
    if not client:
        return {"text": text, "changed": False}

    try:
        resp = client.chat.completions.create(
            model=model,
            messages=[
                {"role": "system", "content": CORRECTION_SYSTEM_PROMPT},
                {"role": "user", "content": f"Field type: {field_type}\nText to correct: {text}"}
            ],
            max_completion_tokens=300
        )
        corrected = resp.choices[0].message.content.strip()
        changed = corrected.lower() != text.lower() or corrected != text
        return {"text": corrected, "changed": changed, "original": text}
    except Exception as e:
        return {"text": text, "changed": False, "error": str(e)}

@app.get("/api/providers")
async def providers():
    return AI_PROVIDERS

@app.get("/")
async def root():
    return FileResponse("static/index.html")

app.mount("/static", StaticFiles(directory="static"), name="static")

import requests
import google.generativeai as genai
from groq import Groq
from app.core.config import settings

class LLMRouter:
    SYSTEM_PROMPT = """
    Anda adalah asisten AI profesional untuk notulen rapat. 
    Tugas Anda adalah merangkum transkrip rapat berikut menjadi notulen terstruktur.
    Format output Anda harus berupa Markdown dan WAJIB mencakup bagian-bagian berikut:
    1. **Ringkasan Singkat**
    2. **Poin-poin Utama**
    3. **Keputusan**
    4. **Tindakan Lanjut (Action Items)**
    """

    @staticmethod
    def generate_minutes(transcript: str, llm_provider: str) -> str:
        if not transcript or not transcript.strip():
            return "Transkrip kosong. Tidak ada notulen yang dapat dibuat."
        
        # Check provider using startswith for more robust matching
        if llm_provider.startswith("gemini"):
            return LLMRouter._generate_with_gemini(transcript)
        elif llm_provider.startswith("groq-llama"):
            return LLMRouter._generate_with_groq_llama(transcript)
        elif llm_provider.startswith("local-qwen"):
            return LLMRouter._generate_with_ollama(transcript)
        else:
            raise NotImplementedError(f"LLM Provider '{llm_provider}' is not supported yet.")

    @staticmethod
    def _generate_with_gemini(transcript: str) -> str:
        try:
            if not settings.GEMINI_API_KEY:
                raise ValueError("GEMINI_API_KEY is not set.")
                
            genai.configure(api_key=settings.GEMINI_API_KEY)
            model = genai.GenerativeModel('gemini-2.5-flash-lite')
            prompt = f"{LLMRouter.SYSTEM_PROMPT}\n\nTranskrip Rapat:\n{transcript}"
            
            response = model.generate_content(prompt)
            return response.text
        except Exception as e:
            print(f"Error generating minutes with Gemini: {e}")
            raise RuntimeError(f"Gemini API Error: {e}")

    @staticmethod
    def _generate_with_groq_llama(transcript: str) -> str:
        try:
            if not settings.GROQ_API_KEY:
                raise ValueError("GROQ_API_KEY is not set.")
                
            client = Groq(api_key=settings.GROQ_API_KEY)
            completion = client.chat.completions.create(
                model="llama3-70b-8192",
                messages=[
                    {"role": "system", "content": LLMRouter.SYSTEM_PROMPT},
                    {"role": "user", "content": f"Transkrip Rapat:\n{transcript}"}
                ],
                temperature=0.2,
            )
            return completion.choices[0].message.content
        except Exception as e:
            print(f"Error generating minutes with Groq Llama: {e}")
            raise RuntimeError(f"Groq API Error: {e}")

    @staticmethod
    def _generate_with_ollama(transcript: str) -> str:
        try:
            url = f"{settings.OLLAMA_BASE_URL.rstrip('/')}/api/generate"
            prompt = f"{LLMRouter.SYSTEM_PROMPT}\n\nTranskrip Rapat:\n{transcript}"
            
            payload = {
                "model": "qwen2.5:14b",
                "prompt": prompt,
                "stream": False
            }
            
            print(f"Sending LLM request to local Ollama ({settings.OLLAMA_BASE_URL})...")
            response = requests.post(url, json=payload, timeout=300) # timeout 5 minutes to accommodate large transcripts
            response.raise_for_status()
            
            data = response.json()
            return data.get("response", "")
        except Exception as e:
            print(f"Error generating minutes with local Ollama: {e}")
            raise RuntimeError(f"Ollama API Error: {e}")

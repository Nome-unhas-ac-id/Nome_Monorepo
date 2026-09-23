import os
from groq import Groq
from app.core.config import settings

class STTRouter:
    @staticmethod
    def transcribe_chunks(chunk_paths: list[str], stt_provider: str) -> str:
        if not chunk_paths:
            return ""
            
        full_transcript = []
        
        if stt_provider == "groq-whisper":
            if not settings.GROQ_API_KEY:
                raise ValueError("GROQ_API_KEY is not set in environment variables.")
                
            client = Groq(api_key=settings.GROQ_API_KEY)
            
            for chunk_path in chunk_paths:
                if not os.path.exists(chunk_path):
                    continue
                    
                print(f"Sending {chunk_path} to Groq API...")
                with open(chunk_path, "rb") as file:
                    transcription = client.audio.transcriptions.create(
                      file=(os.path.basename(chunk_path), file.read()),
                      model="whisper-large-v3"
                    )
                    
                    if transcription and hasattr(transcription, 'text'):
                        full_transcript.append(transcription.text)
                        
        else:
            raise NotImplementedError(f"STT Provider '{stt_provider}' is not supported yet.")
            
        return " ".join(full_transcript).strip()

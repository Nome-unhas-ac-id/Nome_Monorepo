import os
import subprocess
import glob

class AudioProcessor:
    @staticmethod
    def process_audio(input_file_path: str, output_dir: str, segment_time: int = 600) -> list[str]:
        """
        Process audio by downsampling (16kHz, mono, mp3) and chunking.
        :param input_file_path: Path to the input audio file.
        :param output_dir: Directory to save the output chunks.
        :param segment_time: Duration of each chunk in seconds (default: 600s or 10 mins).
        :return: List of file paths to the generated chunks.
        """
        if not os.path.exists(output_dir):
            os.makedirs(output_dir, exist_ok=True)
            
        # Get base name for chunks based on the input file
        base_name = os.path.splitext(os.path.basename(input_file_path))[0]
        output_pattern = os.path.join(output_dir, f"{base_name}_chunk_%03d.mp3")
        
        # FFmpeg command
        # -y : overwrite output files without asking
        # -i : input file
        # -ar 16000 : sample rate 16kHz
        # -ac 1 : 1 channel (mono)
        # -c:a libmp3lame : MP3 codec
        # -f segment : use segment muxer
        # -segment_time : duration of each segment in seconds
        command = [
            "ffmpeg", "-y",
            "-i", input_file_path,
            "-ar", "16000",
            "-ac", "1",
            "-c:a", "libmp3lame",
            "-f", "segment",
            "-segment_time", str(segment_time),
            output_pattern
        ]
        
        try:
            # Run ffmpeg command
            subprocess.run(command, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        except subprocess.CalledProcessError as e:
            error_msg = e.stderr.decode('utf-8', errors='ignore')
            print(f"FFmpeg failed: {error_msg}")
            raise RuntimeError(f"Audio processing failed: {e}")
            
        # Collect generated chunks
        search_pattern = os.path.join(output_dir, f"{base_name}_chunk_*.mp3")
        chunks = sorted(glob.glob(search_pattern))
        
        return chunks

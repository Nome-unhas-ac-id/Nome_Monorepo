#!/bin/bash

# Load environment variables from .env file if it exists
if [ -f ".env" ]; then
    export $(cat .env | grep -v '^#' | xargs)
fi

DOWNLOAD_LOCAL_LLM=${DOWNLOAD_LOCAL_LLM:-false}
DEFAULT_LOCAL_LLM_MODEL=${LLM_OLLAMA_MODEL:-${DEFAULT_LOCAL_LLM_MODEL:-"qwen3:4b"}}
OLLAMA_BASE_URL=${OLLAMA_BASE_URL:-"http://ollama:11434"}

if [ "$DOWNLOAD_LOCAL_LLM" = "true" ]; then
    echo "Downloading local LLM model: $DEFAULT_LOCAL_LLM_MODEL from $OLLAMA_BASE_URL..."
    curl -X POST "$OLLAMA_BASE_URL/api/pull" -d "{\"name\": \"$DEFAULT_LOCAL_LLM_MODEL\"}"
    echo -e "\nDownload complete."
else
    echo "DOWNLOAD_LOCAL_LLM is not true. Skipping local model download."
fi

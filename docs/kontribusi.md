# Cara berkontribusi

## Branch

- `main` selalu bisa dijalankan. Jangan push langsung ke `main`.
- Buat branch dari `main` dengan awalan bagian yang diubah: `ai/nama-fitur`, `backend/nama-fitur`, `frontend/nama-fitur`, atau `docs/...`.
- Satu PR boleh mengubah beberapa folder sekaligus bila perubahannya saling terkait (misalnya field baru di AI dan backend).

## Commit

Format: `jenis(bagian): ringkasan`, misalnya:

```
feat(ai): kirim client_reference di webhook
fix(backend): terima field error dari webhook gagal
docs(api): tambah skema minutes terstruktur
```

Jenis: `feat`, `fix`, `docs`, `refactor`, `test`, `chore`.

## Pull request

- Minimal satu review dari anggota lain sebelum merge.
- Perubahan di `docs/api/openapi.yaml` direview oleh pemilik `ai/` dan `backend/`.
- CI harus hijau. CI hanya menjalankan pemeriksaan untuk folder yang berubah.

## Pemilik bagian

| Folder | Pemilik |
|---|---|
| `ai/` | (isi nama) |
| `backend/` | (isi nama) |
| `frontend/` | (isi nama) |

#!/bin/bash
# E2E Mode Learn via api.php pada server PHP sementara + database uji quizb_learn_test.
set -u
D=/tmp/quizb-learn-check; B=http://127.0.0.1:8099/api.php; J=/tmp/learn-e2e.cookies; rm -f $J
PASS=0; FAIL=0
ok(){ if [ "$1" = 1 ]; then PASS=$((PASS+1)); echo "  ok   $2"; else FAIL=$((FAIL+1)); echo "  FAIL $2"; fi; }
py(){ python3 -c "import json,sys; d=json.load(sys.stdin); $1"; }
csrf(){ curl -s -D - -o /dev/null -b $J -c $J "$B?action=auth.csrf" | tr -d '\r' | awk -F': ' 'tolower($1)=="x-csrf-token"{print $2}'; }
post(){ curl -s -b $J -c $J -H "Content-Type: application/json" -H "X-CSRF-Token: $(csrf)" -X POST "$B?action=$1" -d "$2"; }

HASH=$(php -r 'echo password_hash("Rahasia#123", PASSWORD_DEFAULT);')
sudo mysql quizb_learn_test -e "
 INSERT INTO users (name,email,password_hash,role,is_active,email_verified_at,has_onboarded) VALUES
  ('Guru E2E','guru-e2e@test.local','$HASH','pengajar',1,NOW(),1),
  ('Siswa E2E','siswa-e2e@test.local','$HASH','pelajar',1,NOW(),1);
 INSERT INTO categories (name,slug) VALUES ('IPA E2E','ipa-e2e');"
T=$(sudo mysql quizb_learn_test -N -e "SELECT id FROM users WHERE email='guru-e2e@test.local'")
CAT=$(sudo mysql quizb_learn_test -N -e "SELECT id FROM categories WHERE slug='ipa-e2e'")
sudo mysql quizb_learn_test -e "INSERT INTO classes (name,join_code,teacher_id) VALUES ('Kelas E2E','E2E$RANDOM',$T)"
CLS=$(sudo mysql quizb_learn_test -N -e "SELECT id FROM classes WHERE teacher_id=$T")

cd $D && sudo -u www-data php -d upload_max_filesize=40M -d post_max_size=48M -S 127.0.0.1:8099 -t $D >/tmp/learn-e2e-server.log 2>&1 &
SRV=$!; sleep 1.5

echo "[A] Login pengajar"
R=$(post auth.login '{"email":"guru-e2e@test.local","password":"Rahasia#123"}')
ok $(echo "$R" | py 'print(1 if d.get("success") else 0)') "login"
R=$(curl -s -b $J "$B?action=learn.status"); ok $(echo "$R" | py 'print(1 if d["data"]["ai_configured"] else 0)') "learn.status: Gemini terkonfigurasi"

echo "[B] Impor PPTX → pilih slide"
R=$(curl -s -b $J -c $J -H "X-CSRF-Token: $(csrf)" -F "file=@$D/tests/sample-learn.pptx" -F "title=Ekosistem E2E" -F "category_id=$CAT" "$B?action=learn.import")
MID=$(echo "$R" | py 'print(d["data"]["id"])' 2>/dev/null || echo 0)
ok $(echo "$R" | py 'print(1 if len(d["data"]["slides"])==6 else 0)') "learn.import: 6 slide (material $MID)"
ok $(echo "$R" | py 's=d["data"]["slides"]; print(1 if d["data"]["render"]["rendered"]==5 and s[4]["slide_image"] is None and all(s[i]["slide_image"] for i in (0,1,2,3,5)) else 0)') "learn.import: 5 gambar slide asli, slide tersembunyi dilewati"
IMG=$(echo "$R" | py 'print(d["data"]["slides"][1]["slide_image"])')
ok $([ "$(curl -s -o /dev/null -w '%{http_code}:%{content_type}' "http://127.0.0.1:8099/$IMG")" = "200:image/jpeg" ] && echo 1 || echo 0) "gambar slide dapat diakses ($IMG)"
SL=$(echo "$R" | py 'print(" ".join(str(s["id"]) for s in d["data"]["slides"]))'); set -- $SL; S1=$1; S2=$2; S3=$3; S4=$4
R=$(post learn.save_slides "{\"material_id\":$MID,\"slides\":[{\"id\":$S1,\"title\":\"Ekosistem dan Rantai Makanan\",\"body\":\"IPA\",\"is_selected\":0,\"question_count\":2},{\"id\":$S2,\"title\":\"Komponen Ekosistem\",\"body\":\"Biotik dan abiotik saling bergantung.\",\"is_selected\":1,\"question_count\":2},{\"id\":$S3,\"title\":\"Piramida Energi\",\"body\":\"Produsen | 10000 kJ\\nKonsumen I | 1000 kJ\",\"is_selected\":1,\"question_count\":1}]}")
ok $(echo "$R" | py 'print(1 if [s["is_selected"] for s in d["data"]["slides"]]==[0,1,1] else 0)') "learn.save_slides: pilihan tersimpan, slide lain terhapus"
R=$(curl -s -b $J -c $J -H "X-CSRF-Token: $(csrf)" -F "material_id=$MID" -F "file=@$D/tests/sample-learn.pptx" "$B?action=learn.render")
ok $(echo "$R" | py 'print(1 if d.get("success") and all(s["slide_image"] for s in d["data"]["slides"]) else 0)') "learn.render: gambar slide diperbarui dari PPTX asal"

echo "[C] Generate Gemini → review → manual"
R=$(post learn.generate "{\"material_id\":$MID,\"slide_id\":$S2,\"count\":2}")
ok $(echo "$R" | py 'print(1 if d.get("success") and len(d["data"]["drafts"])==2 else 0)') "learn.generate slide 2: 2 usulan"
IDS=$(echo "$R" | py 'print(json.dumps([x["id"] for x in d["data"]["drafts"]]))')
R=$(post learn.publish "{\"material_id\":$MID,\"category_id\":$CAT}"); ok $(echo "$R" | py 'print(1 if not d.get("success") else 0)') "publish ditolak saat usulan belum direview"
R=$(post learn.draft_status "{\"material_id\":$MID,\"ids\":$IDS,\"status\":\"approved\"}"); ok $(echo "$R" | py 'print(1 if d["data"]["updated"]==2 else 0)') "learn.draft_status: 2 disetujui"
R=$(post learn.draft_save "{\"material_id\":$MID,\"slide_id\":$S3,\"question_text\":\"Jika energi produsen 10000 kJ, analisis energi konsumen II?\",\"options\":[\"10 kJ\",\"100 kJ\",\"1000 kJ\",\"5000 kJ\",\"10000 kJ\"],\"correct_index\":1,\"explanation\":\"Aturan 10%.\",\"status\":\"approved\"}")
ok $(echo "$R" | py 'print(1 if d["data"]["status"]=="approved" else 0)') "learn.draft_save: soal manual slide 3"
R=$(post learn.draft_save "{\"material_id\":$MID,\"slide_id\":$S3,\"question_text\":\"Tidak lengkap\",\"options\":[\"a\",\"b\"],\"correct_index\":0}")
ok $(echo "$R" | py 'print(1 if not d.get("success") else 0)') "validasi: pilihan wajib 5"

echo "[D] Publish → kuis & mode Learn"
R=$(post learn.publish "{\"material_id\":$MID,\"category_id\":$CAT,\"difficulty\":\"hard\",\"skip_pending\":1}")
QID=$(echo "$R" | py 'print(d["data"]["quiz"]["id"])')
ok $(echo "$R" | py 'print(1 if int(d["data"]["quiz"]["total_questions"])>=3 else 0)') "learn.publish: kuis $QID terbit"
R=$(curl -s -b $J "$B?action=quiz.get&id=$QID"); ok $(echo "$R" | py 'print(1 if d["data"]["has_learn"] else 0)') "quiz.get: has_learn=true"
R=$(curl -s -b $J "$B?action=quiz.questions&id=$QID&mode=learn")
ok $(echo "$R" | py 'print(1 if len(d["data"]["learn_slides"])==2 and all("correct_option_id" in q and "explanation" in q for q in d["data"]["questions"]) else 0)') "quiz.questions mode=learn: 2 slide, kunci+pembahasan"
ok $(echo "$R" | py 'print(1 if all(s.get("slide_image") for s in d["data"]["learn_slides"]) else 0)') "quiz.questions: slide pemain berupa gambar slide asli"
ok $(echo "$R" | py 'qs=[q["id"] for q in d["data"]["questions"]]; order=[i for s in d["data"]["learn_slides"] for i in s["question_ids"]]; print(1 if qs[:len(order)]==order else 0)') "urutan soal mengikuti slide"
ANS=$(echo "$R" | py 'print(json.dumps({"quiz_id":d["data"]["quiz"]["id"],"mode":"learn","question_ids":[q["id"] for q in d["data"]["questions"]],"answers":[{"question_id":q["id"],"option_id":q["correct_option_id"]} for q in d["data"]["questions"]],"time_taken":42}))')
R=$(post attempt.submit "$ANS"); AID=$(echo "$R" | py 'print(d["data"]["attempt_id"])')
ok $(echo "$R" | py 'print(1 if d.get("success") else 0)') "attempt.submit mode=learn (attempt $AID)"
ok $([ "$(sudo mysql quizb_learn_test -N -e "SELECT mode FROM attempts WHERE id=$AID")" = learn ] && echo 1 || echo 0) "attempts.mode tersimpan 'learn'"
R=$(curl -s "$B?action=quiz.questions&id=999999&mode=learn"); ok $(echo "$R" | py 'print(1 if not d.get("success") else 0)') "kuis tanpa materi menolak mode learn"

echo "[E] Jadikan tugas mode Learn"
R=$(post assignment.create "{\"class_id\":$CLS,\"quiz_ids\":[$QID],\"title\":\"Tugas Learn E2E\",\"mode\":\"learn\"}")
ASG=$(echo "$R" | py 'x=d.get("data") or {}; print(x.get("id") or x.get("assignment_id") or 0)')
ok $(echo "$R" | py 'print(1 if d.get("success") else 0)') "assignment.create mode=learn (id $ASG)"
ok $([ "$(sudo mysql quizb_learn_test -N -e "SELECT mode FROM assignments WHERE title='Tugas Learn E2E'")" = learn ] && echo 1 || echo 0) "assignments.mode = learn"
R=$(curl -s -b $J "$B?action=quiz.questions&id=$QID&mode=learn&assignment_id=$ASG")
ok $(echo "$R" | py 'print(1 if d["data"].get("learn_slides") and not any("correct_option_id" in q for q in d["data"]["questions"]) else 0)') "tugas Learn: slide ada, kunci jawaban tidak bocor"
R=$(post assignment.create "{\"class_id\":$CLS,\"quiz_ids\":[$QID],\"title\":\"Tugas Learn 1 per slide\",\"mode\":\"learn\",\"max_questions\":1,\"shuffle_questions\":0}")
ASG1=$(sudo mysql quizb_learn_test -N -e "SELECT id FROM assignments WHERE title='Tugas Learn 1 per slide'")
R=$(curl -s -b $J "$B?action=quiz.questions&id=$QID&mode=learn&assignment_id=$ASG1")
ok $(echo "$R" | py 'sl=d["data"]["learn_slides"]; print(1 if all(len(s["question_ids"])<=1 for s in sl) and len(d["data"]["questions"])==sum(len(s["question_ids"]) for s in sl)==2 else 0)') "tugas Learn max 1 soal/slide: tiap slide ≤1 soal (total 2)"
R=$(curl -s -b $J "$B?action=quiz.questions&id=$QID&mode=exam&assignment_id=$ASG1")
ok $(echo "$R" | py 'print(1 if len(d["data"]["questions"])==1 else 0)') "mode non-Learn tetap memakai max_questions sebagai total"
R=$(curl -s -b $J "$B?action=learn.list"); ok $(echo "$R" | py 'print(1 if d["data"][0]["status"]=="published" else 0)') "learn.list menampilkan status terbit"

echo "[F] Otorisasi"
J2=/tmp/learn-e2e-siswa.cookies; rm -f $J2
T2=$(curl -s -D - -o /dev/null -c $J2 "$B?action=auth.csrf" | tr -d '\r' | awk -F': ' 'tolower($1)=="x-csrf-token"{print $2}')
curl -s -b $J2 -c $J2 -H "Content-Type: application/json" -H "X-CSRF-Token: $T2" -X POST "$B?action=auth.login" -d '{"email":"siswa-e2e@test.local","password":"Rahasia#123"}' >/dev/null
R=$(curl -s -b $J2 "$B?action=learn.list"); ok $(echo "$R" | py 'print(1 if d.get("code")==403 or not d.get("success") else 0)') "pelajar ditolak dari learn.list"
R=$(curl -s -b $J2 "$B?action=learn.get&id=$MID"); ok $(echo "$R" | py 'print(1 if not d.get("success") else 0)') "pelajar ditolak dari learn.get"
R=$(curl -s -H "Content-Type: application/json" -X POST "$B?action=learn.delete" -d "{\"material_id\":$MID}"); ok $(echo "$R" | py 'print(1 if not d.get("success") else 0)') "POST tanpa sesi/CSRF ditolak"

R=$(post learn.delete "{\"material_id\":$MID}"); ok $(echo "$R" | py 'print(1 if d.get("success") else 0)') "learn.delete"
kill $SRV 2>/dev/null; wait $SRV 2>/dev/null
grep -iE "fatal|warning|error" /tmp/learn-e2e-server.log | grep -v " 200 " | head -5
echo; echo "Hasil E2E: $PASS lolos, $FAIL gagal"
[ $FAIL = 0 ]

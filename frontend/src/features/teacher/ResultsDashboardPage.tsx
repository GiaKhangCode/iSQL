import { useLanguage } from "@/shared/context/LanguageContext";
import { useState } from "react";
import { useSearchParams } from "react-router-dom";
import { ResultsList } from "@/features/teacher/ResultsList";

export function ResultsDashboardPage({defaultKind="assignments",onlyExams=false}:{defaultKind?:"assignments"|"exams";onlyExams?:boolean}={}) {
  const {t}=useLanguage("teacher");
  const [params,setParams]=useSearchParams();
  const [kind,setKind]=useState<"assignments"|"exams">(()=>onlyExams || (params.get("kind") || defaultKind)==="exams"?"exams":"assignments");
  const [visited,setVisited]=useState<("assignments"|"exams")[]>(()=>[kind]);
  const switchKind=()=>{
    const nextKind=kind==="assignments"?"exams":"assignments";
    setKind(nextKind);
    setVisited(previous=>previous.includes(nextKind)?previous:[...previous,nextKind]);
    setParams(previous=>{const next=new URLSearchParams(previous);next.set("kind",nextKind);return next;},{replace:true});
  };
  return <div className="teacher-page teacher-results-dashboard">
    {onlyExams ? <ResultsList isExamSession/> : (["assignments","exams"] as const).map(tab=><div key={tab} id={`results-panel-${tab}`} role="region" aria-label={t(tab==="assignments"?"Assignments":"Examinations")} hidden={kind!==tab}>
      <ResultsList isExamSession={tab==="exams"} active={visited.includes(tab)} onSwitchKind={switchKind}/>
    </div>)}
  </div>;
}
